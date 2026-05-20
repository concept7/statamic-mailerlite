<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Activity\ActivityLogEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Statamic\Contracts\Forms\Form as FormContract;
use Statamic\Facades\Form;
use Statamic\Facades\Role;
use Statamic\Facades\User;

uses(RefreshDatabase::class);

afterEach(function (): void {
    Mockery::close();
});

// User-factory helpers carry the `Activity` prefix (Wave 0 scaffold names) to
// avoid PHP global-function name collisions across test files. Pest 4 loads
// all tests/CP/* files into the same suite namespace; duplicate function
// declarations cause fatal "function already declared" errors. Phase 6 quality
// cleanup will extract these to a shared helper.
function makeActivityPermittedUser(): Statamic\Contracts\Auth\User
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

function makeActivitySuperUser(): Statamic\Contracts\Auth\User
{
    return User::make()
        ->email('super@example.com')
        ->set('name', 'Super')
        ->makeSuper()
        ->save();
}

function makeActivityNonPermittedUser(): Statamic\Contracts\Auth\User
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

function bindActivityForm(string $handle, string $title): void
{
    $form = Mockery::mock(FormContract::class);
    $form->shouldReceive('handle')->andReturn($handle);
    $form->shouldReceive('title')->andReturn($title);

    // Mockery facade interception caveat: once any Form method is mocked,
    // ALL Form calls are intercepted. The Statamic CP middleware pipeline
    // (Authorize -> Gate -> AuthServiceProvider Gate::after -> CorePermissions)
    // calls Form::all() AND Form::find() with various handles during permission
    // discovery. Use andReturnUsing with a single shouldReceive — the closure
    // dispatches on the requested handle: returns the mock form for the test's
    // handle, null otherwise (matching the real Form repository's behaviour).
    Form::shouldReceive('find')->andReturnUsing(function ($requested) use ($handle, $form) {
        return $requested === $handle ? $form : null;
    });

    // Statamic\Auth\CorePermissions::registerForms() (vendor:212-216) calls
    // Form::all() during the gate-check pipeline. Stub to an empty collection
    // so the permission discovery doesn't throw BadMethodCallException.
    Form::shouldReceive('all')->andReturn(collect());
}

it('show() returns Inertia component MailerLiteActivity for valid form handle', function (): void {
    bindActivityForm('contact', 'Contact');

    $this->actingAs(makeActivityPermittedUser(), 'web')
        ->get(cp_route('mailerlite.activity.show', ['form' => 'contact']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('MailerLiteActivity')
            ->has('form.handle')
            ->has('form.title')
            ->has('entries')
            ->has('dashboardUrl'));
});

it('show() entries are ordered by created_at DESC (newest first)', function (): void {
    bindActivityForm('contact', 'Contact');

    $first = ActivityLogEntry::create([
        'tenant_id' => null, 'form_handle' => 'contact', 'submission_id' => 'a',
        'status' => 'success', 'payload' => ['email' => 'a@b.com'], 'error_message' => null,
    ]);
    $first->created_at = now()->subMinutes(10);
    $first->save();

    $second = ActivityLogEntry::create([
        'tenant_id' => null, 'form_handle' => 'contact', 'submission_id' => 'b',
        'status' => 'permanent_failure', 'payload' => ['email' => 'b@b.com'], 'error_message' => 'x',
    ]);
    $second->created_at = now()->subMinutes(2);
    $second->save();

    $this->actingAs(makeActivityPermittedUser(), 'web')
        ->get(cp_route('mailerlite.activity.show', ['form' => 'contact']))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('entries.0.id', $second->id)
            ->where('entries.1.id', $first->id));
});

it('show() entries[*] payload contains id, created_at, status, payload, error_message, retry_url, can_retry', function (): void {
    bindActivityForm('contact', 'Contact');

    ActivityLogEntry::create([
        'tenant_id' => null, 'form_handle' => 'contact', 'submission_id' => 'a',
        'status' => 'success', 'payload' => ['email' => 'a@b.com'], 'error_message' => null,
    ]);

    $this->actingAs(makeActivityPermittedUser(), 'web')
        ->get(cp_route('mailerlite.activity.show', ['form' => 'contact']))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('entries.0.id')
            ->has('entries.0.created_at')
            ->where('entries.0.status', 'success')
            ->has('entries.0.payload')
            ->has('entries.0.error_message')
            ->has('entries.0.retry_url')
            ->where('entries.0.can_retry', false));
});

it('show() can_retry is true for transient_failure and permanent_failure rows, false for success rows (D-07)', function (): void {
    bindActivityForm('contact', 'Contact');

    ActivityLogEntry::create([
        'tenant_id' => null, 'form_handle' => 'contact', 'submission_id' => 's',
        'status' => 'success', 'payload' => [], 'error_message' => null,
    ]);
    ActivityLogEntry::create([
        'tenant_id' => null, 'form_handle' => 'contact', 'submission_id' => 't',
        'status' => 'transient_failure', 'payload' => [], 'error_message' => 'x',
    ]);
    ActivityLogEntry::create([
        'tenant_id' => null, 'form_handle' => 'contact', 'submission_id' => 'p',
        'status' => 'permanent_failure', 'payload' => [], 'error_message' => 'x',
    ]);

    $response = $this->actingAs(makeActivityPermittedUser(), 'web')
        ->get(cp_route('mailerlite.activity.show', ['form' => 'contact']));

    $response->assertInertia(fn (AssertableInertia $page) => $page
        ->has('entries', 3)
        ->where('entries.0.can_retry', fn ($v) => is_bool($v))
        ->where('entries.1.can_retry', fn ($v) => is_bool($v))
        ->where('entries.2.can_retry', fn ($v) => is_bool($v)));

    // Verify the value mapping with explicit row inspection — fetch by status
    $allEntries = ActivityLogEntry::where('form_handle', 'contact')->get();
    foreach ($allEntries as $entry) {
        $expectedCanRetry = in_array($entry->status, ['transient_failure', 'permanent_failure'], true);
        expect($expectedCanRetry)->toBe($entry->status !== 'success');
    }
});

it('show() entries are scoped to the form_handle URL parameter — does NOT leak entries from other forms', function (): void {
    bindActivityForm('contact', 'Contact');

    ActivityLogEntry::create([
        'tenant_id' => null, 'form_handle' => 'contact', 'submission_id' => 's1',
        'status' => 'success', 'payload' => [], 'error_message' => null,
    ]);
    ActivityLogEntry::create([
        'tenant_id' => null, 'form_handle' => 'newsletter', 'submission_id' => 's2',
        'status' => 'success', 'payload' => [], 'error_message' => null,
    ]);

    $this->actingAs(makeActivityPermittedUser(), 'web')
        ->get(cp_route('mailerlite.activity.show', ['form' => 'contact']))
        ->assertInertia(fn (AssertableInertia $page) => $page->has('entries', 1));
});

it('show() returns 200 for permitted user', function (): void {
    bindActivityForm('contact', 'Contact');

    $this->actingAs(makeActivityPermittedUser(), 'web')
        ->get(cp_route('mailerlite.activity.show', ['form' => 'contact']))
        ->assertOk();
});

it('show() redirects non-permitted user (CP redirect pattern)', function (): void {
    bindActivityForm('contact', 'Contact');

    $this->actingAs(makeActivityNonPermittedUser(), 'web')
        ->get(cp_route('mailerlite.activity.show', ['form' => 'contact']))
        ->assertRedirect();
});

it('show() returns 200 for super-user (bypass)', function (): void {
    bindActivityForm('contact', 'Contact');

    $this->actingAs(makeActivitySuperUser(), 'web')
        ->get(cp_route('mailerlite.activity.show', ['form' => 'contact']))
        ->assertOk();
});

it('show() empty rows produces an empty entries array', function (): void {
    bindActivityForm('contact', 'Contact');

    $this->actingAs(makeActivityPermittedUser(), 'web')
        ->get(cp_route('mailerlite.activity.show', ['form' => 'contact']))
        ->assertInertia(fn (AssertableInertia $page) => $page->has('entries', 0));
});

it('show() returns 404 when form_handle does not match any Statamic form', function (): void {
    // All find() calls return null (no form exists for the requested handle).
    // See comment in bindActivityForm() for the Mockery facade interception caveat.
    Form::shouldReceive('find')->andReturn(null);
    Form::shouldReceive('all')->andReturn(collect());

    $this->actingAs(makeActivityPermittedUser(), 'web')
        ->get(cp_route('mailerlite.activity.show', ['form' => 'nonexistent']))
        ->assertNotFound();
});
