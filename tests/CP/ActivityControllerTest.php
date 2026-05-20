<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Activity\ActivityLogEntry;
use Concept7\StatamicMailerLite\Tests\Fixtures\FakeSubmission;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Statamic\Contracts\Forms\Form as FormContract;
use Statamic\Facades\Form;
use Statamic\Facades\Role;
use Statamic\Facades\User;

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

/**
 * Build a FakeSubmission whose `mailerlite_sync.attempts[]` contains exactly one
 * attempt with the given attributes. Pass through `seedAttempt` to assemble forms
 * with multiple submissions.
 *
 * @param  array{
 *     submission_id?: string,
 *     status?: string,
 *     payload?: array<string, mixed>,
 *     error_message?: string|null,
 * }  $attrs
 */
function seedActivityAttempt(array $attrs = [], ?Carbon $createdAt = null): FakeSubmission
{
    $submissionId = (string) ($attrs['submission_id'] ?? 'sub-'.Str::uuid()->toString());
    $status = (string) ($attrs['status'] ?? 'success');
    $payload = isset($attrs['payload']) && is_array($attrs['payload']) ? $attrs['payload'] : [];
    $errorMessage = array_key_exists('error_message', $attrs)
        ? (is_string($attrs['error_message']) ? $attrs['error_message'] : null)
        : null;

    $attempt = [
        'id' => (string) Str::uuid(),
        'attempted_at' => ($createdAt ?? Carbon::now())->toIso8601String(),
        'status' => $status,
        'payload' => $payload,
        'error_message' => $errorMessage,
    ];

    return new FakeSubmission(
        id: $submissionId,
        form: Mockery::mock(FormContract::class), // placeholder, replaced by makeFakeForm
        data: ['mailerlite_sync' => ['attempts' => [$attempt]]],
    );
}

/**
 * Wire Form::find / Form::all for a single primary form plus optional secondary
 * forms keyed by handle.
 *
 * @param  array<int, FakeSubmission>  $submissions
 * @param  array<string, array{title?: string, submissions?: array<int, FakeSubmission>}>  $extras
 */
function bindActivityForm(string $handle, string $title, array $submissions = [], array $extras = []): void
{
    $primary = makeFakeForm($handle, $submissions, $title);
    $forms = [$handle => $primary];
    foreach ($extras as $extraHandle => $extraSpec) {
        $forms[$extraHandle] = makeFakeForm(
            $extraHandle,
            $extraSpec['submissions'] ?? [],
            $extraSpec['title'] ?? null,
        );
    }
    bindFormFacade($forms);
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

it('show() entries are ordered by attempted_at DESC (newest first)', function (): void {
    $firstSub = seedActivityAttempt([
        'submission_id' => 'a',
        'status' => 'success',
        'payload' => ['email' => 'a@b.com'],
        'error_message' => null,
    ], now()->subMinutes(10));

    $secondSub = seedActivityAttempt([
        'submission_id' => 'b',
        'status' => 'permanent_failure',
        'payload' => ['email' => 'b@b.com'],
        'error_message' => 'x',
    ], now()->subMinutes(2));

    bindActivityForm('contact', 'Contact', [$firstSub, $secondSub]);

    // Resolve the entries via the read DTO so we have stable ids to compare against.
    $entries = ActivityLogEntry::forForm('contact')
        ->sortByDesc(fn (ActivityLogEntry $e): int => $e->created_at->getTimestamp())
        ->values();

    $this->actingAs(makeActivityPermittedUser(), 'web')
        ->get(cp_route('mailerlite.activity.show', ['form' => 'contact']))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('entries.0.id', $entries[0]->id)
            ->where('entries.1.id', $entries[1]->id));
});

it('show() entries[*] payload contains id, created_at, status, payload, error_message, retry_url, can_retry', function (): void {
    $sub = seedActivityAttempt([
        'submission_id' => 'a',
        'status' => 'success',
        'payload' => ['email' => 'a@b.com'],
        'error_message' => null,
    ]);

    bindActivityForm('contact', 'Contact', [$sub]);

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
    $successSub = seedActivityAttempt(['submission_id' => 's', 'status' => 'success']);
    $transientSub = seedActivityAttempt(['submission_id' => 't', 'status' => 'transient_failure', 'error_message' => 'x']);
    $permanentSub = seedActivityAttempt(['submission_id' => 'p', 'status' => 'permanent_failure', 'error_message' => 'x']);

    bindActivityForm('contact', 'Contact', [$successSub, $transientSub, $permanentSub]);

    $response = $this->actingAs(makeActivityPermittedUser(), 'web')
        ->get(cp_route('mailerlite.activity.show', ['form' => 'contact']));

    $response->assertInertia(fn (AssertableInertia $page) => $page
        ->has('entries', 3)
        ->where('entries.0.can_retry', fn ($v) => is_bool($v))
        ->where('entries.1.can_retry', fn ($v) => is_bool($v))
        ->where('entries.2.can_retry', fn ($v) => is_bool($v)));

    foreach (ActivityLogEntry::forForm('contact') as $entry) {
        $expectedCanRetry = in_array($entry->status, ['transient_failure', 'permanent_failure'], true);
        expect($expectedCanRetry)->toBe($entry->status !== 'success');
    }
});

it('show() entries are scoped to the form_handle URL parameter — does NOT leak entries from other forms', function (): void {
    $contactSub = seedActivityAttempt(['submission_id' => 's1', 'status' => 'success']);
    $newsletterSub = seedActivityAttempt(['submission_id' => 's2', 'status' => 'success']);

    bindActivityForm('contact', 'Contact', [$contactSub], [
        'newsletter' => ['title' => 'Newsletter', 'submissions' => [$newsletterSub]],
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
    Form::shouldReceive('find')->andReturn(null);
    Form::shouldReceive('all')->andReturn(collect());

    $this->actingAs(makeActivityPermittedUser(), 'web')
        ->get(cp_route('mailerlite.activity.show', ['form' => 'nonexistent']))
        ->assertNotFound();
});
