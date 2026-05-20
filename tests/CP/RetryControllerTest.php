<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Activity\ActivityLogEntry;
use Concept7\StatamicMailerLite\Storage\StorageDriverInterface;
use Concept7\StatamicMailerLite\Sync\SyncSubscriberJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Mockery\MockInterface;
use Statamic\Contracts\Forms\Form as FormContract;
use Statamic\Facades\Form;
use Statamic\Facades\Role;
use Statamic\Facades\User;

uses(RefreshDatabase::class);

afterEach(function (): void {
    RateLimiter::clear('mailerlite-retry');
    Mockery::close();
});

// User-factory helpers carry the `Retry` prefix (Wave 0 scaffold names) to avoid
// PHP global-function name collisions across test files. Pest 4 loads all
// tests/CP/* files into the same suite namespace; duplicate function declarations
// cause fatal "function already declared" errors. Phase 6 quality cleanup will
// extract these to a shared helper.
function makeRetryPermittedUser(): Statamic\Contracts\Auth\User
{
    $user = User::make()
        ->email('admin+permitted@example.com')
        ->set('name', 'Permitted Admin')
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

function makeRetrySuperUser(): Statamic\Contracts\Auth\User
{
    return User::make()
        ->email('super@example.com')
        ->set('name', 'Super')
        ->makeSuper()
        ->save();
}

function makeRetryNonPermittedUser(): Statamic\Contracts\Auth\User
{
    $user = User::make()
        ->email('regular@example.com')
        ->set('name', 'Regular')
        ->save();
    Role::make()
        ->handle('cp_only')
        ->title('CP Only')
        ->addPermission('access cp')
        ->save();
    $user->assignRole('cp_only')->save();

    return $user;
}

function bindRetryForm(string $handle): void
{
    $form = Mockery::mock(FormContract::class);
    $form->shouldReceive('handle')->andReturn($handle);
    $form->shouldReceive('title')->andReturn(ucfirst($handle));

    // Mockery facade interception caveat (matches ActivityControllerTest pattern):
    // once any Form method is mocked, ALL Form calls are intercepted. The
    // Statamic CP middleware pipeline calls Form::all() AND Form::find() with
    // various handles during permission discovery. Use andReturnUsing with a
    // single shouldReceive — the closure dispatches on the requested handle.
    Form::shouldReceive('find')->andReturnUsing(function ($requested) use ($handle, $form) {
        return $requested === $handle ? $form : null;
    });

    Form::shouldReceive('all')->andReturn(collect());
}

/**
 * WR-04 fix: bind a StorageDriverInterface mock so RetryController can read
 * the per-form `enabled` flag. Defaults to enabled=true (the path most tests
 * exercise); the WR-04 regression test passes enabled=false to assert the
 * 422 short-circuit.
 *
 * @param  array{enabled?: bool, groups?: array<string>, fields?: array<int, array{form_field: string, mailerlite_field: string}>}  $config
 */
function bindRetryDriver(string $handle, array $config = ['enabled' => true, 'groups' => [], 'fields' => []]): MockInterface
{
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getFormConfig')->andReturnUsing(function ($requested) use ($handle, $config) {
        return $requested === $handle ? $config : [];
    });
    app()->instance(StorageDriverInterface::class, $driver);

    return $driver;
}

function makeRetryFailureEntry(string $formHandle = 'contact', ?string $tenantId = null): ActivityLogEntry
{
    return ActivityLogEntry::create([
        'tenant_id' => $tenantId,
        'form_handle' => $formHandle,
        'submission_id' => 'sub-original',
        'status' => 'permanent_failure',
        'payload' => [
            'email' => 'jane@example.com',
            'fields' => ['subscriber_name' => 'Jane'],
            'groups' => ['group-a'],
            'ip_address' => '203.0.113.7',
        ],
        'error_message' => 'Original failure',
    ]);
}

// CP-05 — Retry endpoint
it('store() dispatches SyncSubscriberJob with submissionData = stored payload (CP-05)', function (): void {
    Bus::fake();
    bindRetryForm('contact');
    bindRetryDriver('contact');
    $entry = makeRetryFailureEntry();

    $this->actingAs(makeRetryPermittedUser(), 'web')
        ->post(cp_route('mailerlite.activity.retry', ['form' => 'contact', 'log' => $entry->id]))
        ->assertOk();

    Bus::assertDispatched(SyncSubscriberJob::class, function (SyncSubscriberJob $job) use ($entry): bool {
        return $job->formHandle === 'contact'
            && $job->submissionData === $entry->payload
            && $job->tenantId === $entry->tenant_id;
    });
});

it('store() returns JsonResponse with success:true and message', function (): void {
    Bus::fake();
    bindRetryForm('contact');
    bindRetryDriver('contact');
    $entry = makeRetryFailureEntry();

    $this->actingAs(makeRetryPermittedUser(), 'web')
        ->post(cp_route('mailerlite.activity.retry', ['form' => 'contact', 'log' => $entry->id]))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/json')
        ->assertJson(['success' => true]);
});

// T-04-RETRY-DOUBLE-MAP — guards against re-running mapFields
it('store() does NOT pass null as submissionData — guards against re-running mapFields against stale on-disk submission', function (): void {
    Bus::fake();
    bindRetryForm('contact');
    bindRetryDriver('contact');
    $entry = makeRetryFailureEntry();

    $this->actingAs(makeRetryPermittedUser(), 'web')
        ->post(cp_route('mailerlite.activity.retry', ['form' => 'contact', 'log' => $entry->id]));

    Bus::assertDispatched(SyncSubscriberJob::class, function (SyncSubscriberJob $job): bool {
        return $job->submissionData !== null && is_array($job->submissionData);
    });
});

it('store() preserves entry tenant_id when dispatching the job (Phase 5 readiness)', function (): void {
    Bus::fake();
    bindRetryForm('contact');
    bindRetryDriver('contact');
    $entry = makeRetryFailureEntry('contact', 'tenant-a');

    $this->actingAs(makeRetryPermittedUser(), 'web')
        ->post(cp_route('mailerlite.activity.retry', ['form' => 'contact', 'log' => $entry->id]));

    Bus::assertDispatched(SyncSubscriberJob::class, function (SyncSubscriberJob $job): bool {
        return $job->tenantId === 'tenant-a';
    });
});

it('store() entry-form mismatch returns 404 — entry does not belong to the URL form_handle', function (): void {
    Bus::fake();
    bindRetryForm('newsletter'); // URL form
    bindRetryDriver('newsletter');
    $entry = makeRetryFailureEntry('contact'); // entry belongs to 'contact'

    $this->actingAs(makeRetryPermittedUser(), 'web')
        ->post(cp_route('mailerlite.activity.retry', ['form' => 'newsletter', 'log' => $entry->id]))
        ->assertNotFound();

    Bus::assertNotDispatched(SyncSubscriberJob::class);
});

it('store() returns 404 when entry id does not exist', function (): void {
    Bus::fake();
    bindRetryForm('contact');
    bindRetryDriver('contact');

    $this->actingAs(makeRetryPermittedUser(), 'web')
        ->post(cp_route('mailerlite.activity.retry', ['form' => 'contact', 'log' => '00000000-0000-0000-0000-000000000000']))
        ->assertNotFound();

    Bus::assertNotDispatched(SyncSubscriberJob::class);
});

it('store() applies throttle:mailerlite-retry middleware (D-11)', function (): void {
    $route = Route::getRoutes()->getByName('statamic.cp.mailerlite.activity.retry');
    expect($route->middleware())->toContain('throttle:mailerlite-retry');
});

it('store() rate-limited 6th call within 60s returns 429', function (): void {
    Bus::fake();
    bindRetryForm('contact');
    bindRetryDriver('contact');
    $entry = makeRetryFailureEntry();
    $user = makeRetryPermittedUser();
    $url = cp_route('mailerlite.activity.retry', ['form' => 'contact', 'log' => $entry->id]);

    for ($i = 1; $i <= 5; $i++) {
        $this->actingAs($user, 'web')->post($url)->assertOk();
    }
    $this->actingAs($user, 'web')->post($url)->assertStatus(429);
});

it('store() returns 200 for permitted user dispatching a real failure row', function (): void {
    Bus::fake();
    bindRetryForm('contact');
    bindRetryDriver('contact');
    $entry = makeRetryFailureEntry();

    $this->actingAs(makeRetryPermittedUser(), 'web')
        ->post(cp_route('mailerlite.activity.retry', ['form' => 'contact', 'log' => $entry->id]))
        ->assertOk();
});

// WR-04 regression — retries must honor the form's current `enabled` flag as
// a kill-switch. SubmissionCreatedListener short-circuits when enabled !== true,
// so a disabled form produces no new sync attempts. Without this gate, the
// retry endpoint would still hit MailerLite for old failure rows even after
// the operator toggled the integration off.
it('store() returns 422 and does NOT dispatch the job when form has enabled=false (WR-04)', function (): void {
    Bus::fake();
    bindRetryForm('contact');
    bindRetryDriver('contact', ['enabled' => false, 'groups' => [], 'fields' => []]);
    $entry = makeRetryFailureEntry();

    $this->actingAs(makeRetryPermittedUser(), 'web')
        ->post(cp_route('mailerlite.activity.retry', ['form' => 'contact', 'log' => $entry->id]))
        ->assertStatus(422)
        ->assertJson(['success' => false]);

    Bus::assertNotDispatched(SyncSubscriberJob::class);
});

// WR-07 regression — fallback must trigger on empty-string submission_id, not
// only on null. The null-coalesce ?? does NOT trigger on '', so an empty-string
// original id would have leaked through to the dispatched job, producing a new
// activity-log row keyed on '' — uncorrelatable with the original failure.
it('store() falls back to retry-{row->id} when stored submission_id is empty string (WR-07)', function (): void {
    Bus::fake();
    bindRetryForm('contact');
    bindRetryDriver('contact');
    $entry = ActivityLogEntry::create([
        'tenant_id' => null,
        'form_handle' => 'contact',
        'submission_id' => '', // empty-string original — possible for store: false forms
        'status' => 'permanent_failure',
        'payload' => ['email' => 'jane@example.com', 'fields' => [], 'groups' => []],
        'error_message' => 'x',
    ]);

    $this->actingAs(makeRetryPermittedUser(), 'web')
        ->post(cp_route('mailerlite.activity.retry', ['form' => 'contact', 'log' => $entry->id]))
        ->assertOk();

    Bus::assertDispatched(SyncSubscriberJob::class, function (SyncSubscriberJob $job) use ($entry): bool {
        return $job->submissionId === 'retry-'.$entry->id;
    });
});

it('store() returns 422 when form config is missing entirely — enabled defaults to false (WR-04)', function (): void {
    Bus::fake();
    bindRetryForm('contact');
    bindRetryDriver('other-form'); // driver returns [] for 'contact' (handle mismatch)
    $entry = makeRetryFailureEntry();

    $this->actingAs(makeRetryPermittedUser(), 'web')
        ->post(cp_route('mailerlite.activity.retry', ['form' => 'contact', 'log' => $entry->id]))
        ->assertStatus(422);

    Bus::assertNotDispatched(SyncSubscriberJob::class);
});

it('store() redirects non-permitted user (CP redirect pattern)', function (): void {
    Bus::fake();
    bindRetryForm('contact');
    bindRetryDriver('contact');
    $entry = makeRetryFailureEntry();

    $this->actingAs(makeRetryNonPermittedUser(), 'web')
        ->post(cp_route('mailerlite.activity.retry', ['form' => 'contact', 'log' => $entry->id]))
        ->assertRedirect();

    Bus::assertNotDispatched(SyncSubscriberJob::class);
});

it('store() returns 200 for super-user (bypass)', function (): void {
    Bus::fake();
    bindRetryForm('contact');
    bindRetryDriver('contact');
    $entry = makeRetryFailureEntry();

    $this->actingAs(makeRetrySuperUser(), 'web')
        ->post(cp_route('mailerlite.activity.retry', ['form' => 'contact', 'log' => $entry->id]))
        ->assertOk();
});
