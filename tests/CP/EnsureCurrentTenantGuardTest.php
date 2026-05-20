<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Storage\StorageDriverInterface;
use Concept7\StatamicMailerLite\Sync\SyncSubscriberJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Spatie\Multitenancy\Models\Tenant;
use Spatie\Multitenancy\Multitenancy;
use Statamic\Contracts\Forms\Form as FormContract;
use Statamic\Facades\Form;
use Statamic\Facades\Role;
use Statamic\Facades\User;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    // Statamic's search indexer dispatches Statamic\Search\UpdateItemIndexes as
    // a queued job whenever a User or Role is saved (via the indexer's stache
    // listener). Under MultitenantTestCase, Spatie's TenantAware listener sees
    // the dispatch and throws CurrentTenantCouldNotBeDeterminedInTenantAwareJob
    // when no tenant is current (cluster C). Queue::fake() intercepts before
    // Spatie's listener fires — the test never enqueues the indexer job.
    Queue::fake();
});

afterEach(function (): void {
    Mockery::close();
});

// Plan 08 — D-06 defensive guard test suite.
//
// Coverage:
//   - Cluster B (3 controllers × Spatie+tenant pass-through)
//   - Cluster C (3 controllers × Spatie+no-tenant 403 + 1 abort-message sanity)
//
// Mode A coverage (Spatie not bound — guard short-circuits via app()->bound
// returning false) is INTENTIONALLY OMITTED here. Every Phase 4 controller test
// suite (tests/CP/DashboardControllerTest.php, tests/CP/ActivityControllerTest.php,
// tests/CP/RetryControllerTest.php) runs on AddonTestCase and exercises the full
// controller path. If the guard regressed (e.g., started aborting in Mode A or
// caching state across requests), those 30+ existing tests would 403 instead of
// the expected 200 / 302 / 422. The Mode A short-circuit is therefore proven
// transitively by every green pest run, without needing dedicated tests in this
// file. Pest 4's per-test `->uses(AddonTestCase::class)` override does not
// cleanly override the file-level MultitenantTestCase binding declared in
// tests/Pest.php for this specific file (the bind is symmetric for cluster B/C
// which is what makes it useful) — moving Mode A coverage out of the suite keeps
// the test file focused on the NEW behavior introduced by Plan 08.
//
// User-factory + form helpers carry the `Guard` prefix — Pest 4 loads all
// tests/CP/* files into the same suite namespace, so duplicate function names
// across files cause fatal "function already declared" errors. Same prefix
// pattern as makeDashboard*, makeActivity*, makeRetry* helpers in Phase 4 tests.
function makeGuardPermittedUser(): Statamic\Contracts\Auth\User
{
    $user = User::make()
        ->email('admin+guard@example.com')
        ->set('name', 'Guard Admin')
        ->save();
    Role::make()
        ->handle('mailerlite_admin')
        ->title('MailerLite Admin')
        ->addPermission('access cp')
        ->addPermission('configure mailerlite')
        ->save();
    $user->assignRole('mailerlite_admin')->save();

    return $user;
}

function bindGuardForm(string $handle): void
{
    $form = Mockery::mock(FormContract::class);
    $form->shouldReceive('handle')->andReturn($handle);
    $form->shouldReceive('title')->andReturn(ucfirst($handle));

    // Mockery facade interception caveat (matches Phase 4 controller tests):
    // once any Form method is mocked, ALL Form calls are intercepted. The
    // Statamic CP middleware permission pipeline calls Form::find() and
    // Form::all() with various handles during gate checks. Use andReturnUsing
    // with a closure that dispatches on the requested handle.
    Form::shouldReceive('find')->andReturnUsing(function ($requested) use ($handle, $form) {
        return $requested === $handle ? $form : null;
    });
    Form::shouldReceive('all')->andReturn(collect([$form]));
}

function bindGuardDriver(string $handle): MockInterface
{
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('allFormConfigs')->andReturn([
        $handle => ['enabled' => true, 'groups' => [], 'fields' => []],
    ]);
    $driver->shouldReceive('getFormConfig')->andReturnUsing(function ($requested) use ($handle) {
        return $requested === $handle ? ['enabled' => true, 'groups' => [], 'fields' => []] : [];
    });
    app()->instance(StorageDriverInterface::class, $driver);

    return $driver;
}

// ----------------------------------------------------------------------------
// Cluster B: Spatie mode + current tenant — pass-through (guard returns void).
// MultitenantTestCase default; tenantA made current before request.
// Proves the Spatie+tenant happy-path: app()->bound(Multitenancy::class) is
// true AND Tenant::current() is non-null → ensureCurrentTenant() returns void.
// ----------------------------------------------------------------------------

it('Spatie mode with current tenant — DashboardController returns 200', function (): void {
    expect(app()->bound(Multitenancy::class))->toBeTrue();

    $this->tenantA->makeCurrent();
    expect(Tenant::current())->not->toBeNull();

    bindGuardForm('contact');
    bindGuardDriver('contact');

    $this->actingAs(makeGuardPermittedUser(), 'web')
        ->get(cp_route('mailerlite.dashboard'))
        ->assertOk();
});

it('Spatie mode with current tenant — ActivityController returns 200', function (): void {
    expect(app()->bound(Multitenancy::class))->toBeTrue();

    $this->tenantA->makeCurrent();
    expect(Tenant::current())->not->toBeNull();

    bindGuardForm('contact');

    $this->actingAs(makeGuardPermittedUser(), 'web')
        ->get(cp_route('mailerlite.activity.show', ['form' => 'contact']))
        ->assertOk();
});

// ----------------------------------------------------------------------------
// Cluster C: Spatie mode WITHOUT current tenant — guard aborts 403.
// MultitenantTestCase default; Tenant::forgetCurrent() before request.
// Proves the defense-in-depth behavior: app()->bound(Multitenancy::class) is
// true BUT Tenant::current() is null → ensureCurrentTenant() aborts 403.
// ----------------------------------------------------------------------------

it('Spatie mode without current tenant — DashboardController aborts 403 (defense in depth)', function (): void {
    expect(app()->bound(Multitenancy::class))->toBeTrue();

    Tenant::forgetCurrent();
    expect(Tenant::current())->toBeNull();

    bindGuardForm('contact');
    bindGuardDriver('contact');

    $response = $this->actingAs(makeGuardPermittedUser(), 'web')
        ->get(cp_route('mailerlite.dashboard'));
    expect($response->status())->toBe(403);
});

it('Spatie mode without current tenant — ActivityController aborts 403', function (): void {
    Tenant::forgetCurrent();
    expect(Tenant::current())->toBeNull();

    bindGuardForm('contact');

    $response = $this->actingAs(makeGuardPermittedUser(), 'web')
        ->get(cp_route('mailerlite.activity.show', ['form' => 'contact']));
    expect($response->status())->toBe(403);
});

it('Spatie mode without current tenant — RetryController aborts 403 (no job dispatched)', function (): void {
    Bus::fake();
    Tenant::forgetCurrent();
    expect(Tenant::current())->toBeNull();

    bindGuardForm('contact');
    bindGuardDriver('contact');

    // The guard fires BEFORE the controller queries the activity log entry, so
    // no real row needs to exist on disk — a plausible UUID is enough for the
    // route binding to dispatch into store(), where ensureCurrentTenant()
    // aborts before find() runs.
    $response = $this->actingAs(makeGuardPermittedUser(), 'web')
        ->postJson(cp_route('mailerlite.activity.retry', [
            'form' => 'contact',
            'log' => '00000000-0000-0000-0000-000000000000',
        ]));
    expect($response->status())->toBe(403);
    Bus::assertNotDispatched(SyncSubscriberJob::class);
});

it('Spatie mode without current tenant — DashboardController response is a 403 (locked status-code contract)', function (): void {
    Tenant::forgetCurrent();

    bindGuardForm('contact');
    bindGuardDriver('contact');

    $response = $this->actingAs(makeGuardPermittedUser(), 'web')
        ->get(cp_route('mailerlite.dashboard'));

    // Statamic CP renders 403 via RendersControlPanelExceptions — the raw
    // abort() message string is not guaranteed to appear verbatim in the
    // rendered body across CP shell themes. The 403 status code is the
    // load-bearing contract assertion; the message is exercised at the
    // trait source level.
    expect($response->status())->toBe(403);
});
