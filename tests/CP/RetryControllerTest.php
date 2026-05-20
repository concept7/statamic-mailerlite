<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Activity\ActivityLogEntry;
use Concept7\StatamicMailerLite\Storage\StorageDriverInterface;
use Concept7\StatamicMailerLite\Sync\SyncSubscriberJob;
use Concept7\StatamicMailerLite\Tests\Fixtures\FakeSubmission;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Statamic\Contracts\Forms\Form as FormContract;
use Statamic\Facades\Role;
use Statamic\Facades\User;

afterEach(function (): void {
    RateLimiter::clear('mailerlite-retry');
    Mockery::close();
});

// User-factory helpers carry the `Retry` prefix (Wave 0 scaffold names) to avoid
// PHP global-function name collisions across test files.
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

/**
 * Build a FakeSubmission carrying ONE `mailerlite_sync.attempts[]` entry.
 *
 * @param  array{
 *     submission_id?: string,
 *     status?: string,
 *     payload?: array<string, mixed>,
 *     error_message?: string|null,
 * }  $attrs
 */
function seedRetryAttempt(array $attrs = []): FakeSubmission
{
    $submissionId = (string) ($attrs['submission_id'] ?? 'sub-original');
    $attempt = [
        'id' => (string) Str::uuid(),
        'attempted_at' => Carbon::now()->toIso8601String(),
        'status' => (string) ($attrs['status'] ?? 'permanent_failure'),
        'payload' => isset($attrs['payload']) && is_array($attrs['payload']) ? $attrs['payload'] : [],
        'error_message' => array_key_exists('error_message', $attrs)
            ? (is_string($attrs['error_message']) ? $attrs['error_message'] : null)
            : null,
    ];

    return new FakeSubmission(
        id: $submissionId,
        form: Mockery::mock(FormContract::class), // placeholder, replaced by makeFakeForm
        data: ['mailerlite_sync' => ['attempts' => [$attempt]]],
    );
}

/**
 * Wire a primary form (with optional submissions) into the Form facade. Pass
 * extras keyed by handle for multi-form tests (e.g. cross-form 404 path).
 *
 * @param  array<int, FakeSubmission>  $submissions
 * @param  array<string, array{title?: string, submissions?: array<int, FakeSubmission>}>  $extras
 */
function bindRetryForm(string $handle, array $submissions = [], array $extras = []): void
{
    $primary = makeFakeForm($handle, $submissions);
    $forms = [$handle => $primary];
    foreach ($extras as $extraHandle => $extraSpec) {
        $forms[$extraHandle] = makeFakeForm(
            $extraHandle,
            $extraSpec['submissions'] ?? [],
        );
    }
    bindFormFacade($forms);
}

/**
 * Bind a StorageDriverInterface mock so RetryController can read the per-form
 * `enabled` flag (WR-04). Defaults to enabled=true.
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

/**
 * Resolve the single ActivityLogEntry seeded by seedRetryAttempt() — used so
 * test call sites don't need to know the attempt UUID up-front.
 */
function resolveSeededEntry(string $formHandle): ActivityLogEntry
{
    $entry = ActivityLogEntry::forForm($formHandle)->first();
    expect($entry)->not->toBeNull();

    return $entry;
}

// CP-05 — Retry endpoint
it('store() dispatches SyncSubscriberJob with submissionData = stored payload (CP-05)', function (): void {
    Bus::fake();
    $sub = seedRetryAttempt([
        'payload' => [
            'email' => 'jane@example.com',
            'fields' => ['subscriber_name' => 'Jane'],
            'groups' => ['group-a'],
            'ip_address' => '203.0.113.7',
        ],
        'error_message' => 'Original failure',
    ]);
    bindRetryForm('contact', [$sub]);
    bindRetryDriver('contact');
    $entry = resolveSeededEntry('contact');

    $this->actingAs(makeRetryPermittedUser(), 'web')
        ->post(cp_route('mailerlite.activity.retry', ['form' => 'contact', 'log' => $entry->id]))
        ->assertOk();

    Bus::assertDispatched(SyncSubscriberJob::class, function (SyncSubscriberJob $job) use ($entry): bool {
        return $job->formHandle === 'contact'
            && $job->submissionData === $entry->payload;
    });
});

it('store() returns JsonResponse with success:true and message', function (): void {
    Bus::fake();
    bindRetryForm('contact', [seedRetryAttempt()]);
    bindRetryDriver('contact');
    $entry = resolveSeededEntry('contact');

    $this->actingAs(makeRetryPermittedUser(), 'web')
        ->post(cp_route('mailerlite.activity.retry', ['form' => 'contact', 'log' => $entry->id]))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/json')
        ->assertJson(['success' => true]);
});

// T-04-RETRY-DOUBLE-MAP — guards against re-running mapFields
it('store() does NOT pass null as submissionData — guards against re-running mapFields against stale on-disk submission', function (): void {
    Bus::fake();
    bindRetryForm('contact', [seedRetryAttempt()]);
    bindRetryDriver('contact');
    $entry = resolveSeededEntry('contact');

    $this->actingAs(makeRetryPermittedUser(), 'web')
        ->post(cp_route('mailerlite.activity.retry', ['form' => 'contact', 'log' => $entry->id]));

    Bus::assertDispatched(SyncSubscriberJob::class, function (SyncSubscriberJob $job): bool {
        return $job->submissionData !== null && is_array($job->submissionData);
    });
});

it('store() entry-form mismatch returns 404 — attempt UUID does not exist within the URL form scope (T-04-IDOR)', function (): void {
    Bus::fake();
    // URL targets 'newsletter' but the attempt was seeded on 'contact'.
    $contactSub = seedRetryAttempt();
    bindRetryForm('newsletter', [], [
        'contact' => ['submissions' => [$contactSub]],
    ]);
    bindRetryDriver('newsletter');
    $entry = resolveSeededEntry('contact');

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
    bindRetryForm('contact', [seedRetryAttempt()]);
    bindRetryDriver('contact');
    $entry = resolveSeededEntry('contact');
    $user = makeRetryPermittedUser();
    $url = cp_route('mailerlite.activity.retry', ['form' => 'contact', 'log' => $entry->id]);

    for ($i = 1; $i <= 5; $i++) {
        $this->actingAs($user, 'web')->post($url)->assertOk();
    }
    $this->actingAs($user, 'web')->post($url)->assertStatus(429);
});

it('store() returns 200 for permitted user dispatching a real failure row', function (): void {
    Bus::fake();
    bindRetryForm('contact', [seedRetryAttempt()]);
    bindRetryDriver('contact');
    $entry = resolveSeededEntry('contact');

    $this->actingAs(makeRetryPermittedUser(), 'web')
        ->post(cp_route('mailerlite.activity.retry', ['form' => 'contact', 'log' => $entry->id]))
        ->assertOk();
});

// WR-04 regression — retries must honor the form's current `enabled` flag.
it('store() returns 422 and does NOT dispatch the job when form has enabled=false (WR-04)', function (): void {
    Bus::fake();
    bindRetryForm('contact', [seedRetryAttempt()]);
    bindRetryDriver('contact', ['enabled' => false, 'groups' => [], 'fields' => []]);
    $entry = resolveSeededEntry('contact');

    $this->actingAs(makeRetryPermittedUser(), 'web')
        ->post(cp_route('mailerlite.activity.retry', ['form' => 'contact', 'log' => $entry->id]))
        ->assertStatus(422)
        ->assertJson(['success' => false]);

    Bus::assertNotDispatched(SyncSubscriberJob::class);
});

// WR-07 — the fallback `retry-{row->id}` path is dead under D-05 because every
// attempt now lives on a real submission with a known id (`forSubmission()`
// stamps the submission_id into the entry). The fallback survives as
// defense-in-depth against pathological data; this test pins that behavior.
it('store() preserves the submission id from the seeded attempt (D-05)', function (): void {
    Bus::fake();
    $sub = seedRetryAttempt([
        'submission_id' => 'real-submission-id',
        'payload' => ['email' => 'x@y.com', 'fields' => [], 'groups' => []],
    ]);
    bindRetryForm('contact', [$sub]);
    bindRetryDriver('contact');
    $entry = resolveSeededEntry('contact');

    $this->actingAs(makeRetryPermittedUser(), 'web')
        ->post(cp_route('mailerlite.activity.retry', ['form' => 'contact', 'log' => $entry->id]))
        ->assertOk();

    Bus::assertDispatched(SyncSubscriberJob::class, function (SyncSubscriberJob $job): bool {
        return $job->submissionId === 'real-submission-id';
    });
});

it('store() returns 422 when form config is missing entirely — enabled defaults to false (WR-04)', function (): void {
    Bus::fake();
    bindRetryForm('contact', [seedRetryAttempt()]);
    bindRetryDriver('other-form'); // driver returns [] for 'contact' (handle mismatch)
    $entry = resolveSeededEntry('contact');

    $this->actingAs(makeRetryPermittedUser(), 'web')
        ->post(cp_route('mailerlite.activity.retry', ['form' => 'contact', 'log' => $entry->id]))
        ->assertStatus(422);

    Bus::assertNotDispatched(SyncSubscriberJob::class);
});

it('store() redirects non-permitted user (CP redirect pattern)', function (): void {
    Bus::fake();
    bindRetryForm('contact', [seedRetryAttempt()]);
    bindRetryDriver('contact');
    $entry = resolveSeededEntry('contact');

    $this->actingAs(makeRetryNonPermittedUser(), 'web')
        ->post(cp_route('mailerlite.activity.retry', ['form' => 'contact', 'log' => $entry->id]))
        ->assertRedirect();

    Bus::assertNotDispatched(SyncSubscriberJob::class);
});

it('store() returns 200 for super-user (bypass)', function (): void {
    Bus::fake();
    bindRetryForm('contact', [seedRetryAttempt()]);
    bindRetryDriver('contact');
    $entry = resolveSeededEntry('contact');

    $this->actingAs(makeRetrySuperUser(), 'web')
        ->post(cp_route('mailerlite.activity.retry', ['form' => 'contact', 'log' => $entry->id]))
        ->assertOk();
});
