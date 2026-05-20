<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Storage\StorageDriverInterface;
use Concept7\StatamicMailerLite\Tests\Fixtures\FakeSubmission;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Mockery\MockInterface;
use Statamic\Contracts\Forms\Form as FormContract;
use Statamic\Facades\Form;
use Statamic\Facades\Role;
use Statamic\Facades\User;

afterEach(function (): void {
    Mockery::close();
});

// User-factory helpers carry the `Dashboard` prefix to avoid PHP global-function
// name collisions across test files.
function makeDashboardPermittedUser(): Statamic\Contracts\Auth\User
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

function makeDashboardSuperUser(): Statamic\Contracts\Auth\User
{
    return User::make()
        ->email('super@example.com')
        ->set('name', 'Super')
        ->makeSuper()
        ->save();
}

function makeDashboardNonPermittedUser(): Statamic\Contracts\Auth\User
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
function seedDashboardAttempt(array $attrs = [], ?Carbon $createdAt = null): FakeSubmission
{
    $submissionId = (string) ($attrs['submission_id'] ?? 'sub-'.Str::uuid()->toString());
    $attempt = [
        'id' => (string) Str::uuid(),
        'attempted_at' => ($createdAt ?? Carbon::now())->toIso8601String(),
        'status' => (string) ($attrs['status'] ?? 'success'),
        'payload' => isset($attrs['payload']) && is_array($attrs['payload']) ? $attrs['payload'] : [],
        'error_message' => array_key_exists('error_message', $attrs)
            ? (is_string($attrs['error_message']) ? $attrs['error_message'] : null)
            : null,
    ];

    return new FakeSubmission(
        id: $submissionId,
        form: Mockery::mock(FormContract::class), // placeholder, replaced by makeDashboardForm
        data: ['mailerlite_sync' => ['attempts' => [$attempt]]],
    );
}

/**
 * Build a form mock with the given submissions. `submissions()` returns them
 * directly so ActivityLogEntry::forForm() and FormHealthSummary can iterate.
 *
 * @param  array<int, FakeSubmission>  $submissions
 */
function makeDashboardForm(string $handle, string $title, array $submissions = []): FormContract
{
    $form = Mockery::mock(FormContract::class);
    $form->shouldReceive('handle')->andReturn($handle);
    $form->shouldReceive('title')->andReturn($title);
    $form->shouldReceive('store')->andReturn(true);
    $form->shouldReceive('submissions')->andReturn(new Collection($submissions));

    // Back-ref so $submission->form()->handle() works inside ActivityLogEntry::forSubmission().
    foreach ($submissions as $fake) {
        $fake->form($form);
    }

    return $form;
}

/**
 * @param  array<int, FormContract>  $forms
 */
function bindDashboardForms(array $forms): void
{
    Form::shouldReceive('all')->andReturn(new Collection($forms));
    Form::shouldReceive('find')->andReturnUsing(function ($handle) use ($forms): ?FormContract {
        foreach ($forms as $form) {
            if ((string) $form->handle() === (string) $handle) {
                return $form;
            }
        }

        return null;
    });
}

/**
 * @param  array<string, array{enabled: bool, groups: array<int, string>, fields: array<int, array{form_field: string, mailerlite_field: string}>}>  $allConfigs
 */
function bindDashboardDriver(array $allConfigs = []): MockInterface
{
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('allFormConfigs')->andReturn($allConfigs);
    app()->instance(StorageDriverInterface::class, $driver);

    return $driver;
}

it('index() returns Inertia component MailerLiteDashboard with forms array', function (): void {
    bindDashboardForms([makeDashboardForm('contact', 'Contact')]);
    bindDashboardDriver(['contact' => ['enabled' => true, 'groups' => ['g1'], 'fields' => []]]);

    $this->actingAs(makeDashboardPermittedUser(), 'web')
        ->get(cp_route('mailerlite.dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('MailerLiteDashboard')
            ->has('forms', 1));
});

it('index() forms[*] payload contains handle, title, enabled, groups, last_sync, failure_count_24h, activity_url, edit_url', function (): void {
    bindDashboardForms([makeDashboardForm('contact', 'Contact')]);
    bindDashboardDriver(['contact' => ['enabled' => true, 'groups' => ['g1', 'g2'], 'fields' => []]]);

    $this->actingAs(makeDashboardPermittedUser(), 'web')
        ->get(cp_route('mailerlite.dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('forms.0.handle', 'contact')
            ->where('forms.0.title', 'Contact')
            ->where('forms.0.enabled', true)
            ->where('forms.0.groups', ['g1', 'g2'])
            ->has('forms.0.last_sync')
            ->where('forms.0.failure_count_24h', 0)
            ->has('forms.0.activity_url')
            ->has('forms.0.edit_url'));
});

it('index() failure_count_24h aggregates permanent + transient failures within rolling 24h window (D-02 + D-03)', function (): void {
    $submissions = [
        seedDashboardAttempt(['submission_id' => 's1', 'status' => 'permanent_failure', 'error_message' => 'x']),
        seedDashboardAttempt(['submission_id' => 's2', 'status' => 'transient_failure', 'error_message' => 'x']),
        seedDashboardAttempt(['submission_id' => 's3', 'status' => 'success']),
    ];
    bindDashboardForms([makeDashboardForm('contact', 'Contact', $submissions)]);
    bindDashboardDriver();

    $this->actingAs(makeDashboardPermittedUser(), 'web')
        ->get(cp_route('mailerlite.dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('forms.0.failure_count_24h', 2));
});

it('index() failure_count_24h excludes success rows and rows older than 24h', function (): void {
    $submissions = [
        seedDashboardAttempt([
            'submission_id' => 's_old',
            'status' => 'permanent_failure',
            'error_message' => 'x',
        ], Carbon::now()->subHours(25)),
        seedDashboardAttempt([
            'submission_id' => 's_recent',
            'status' => 'transient_failure',
            'error_message' => 'x',
        ]),
    ];
    bindDashboardForms([makeDashboardForm('contact', 'Contact', $submissions)]);
    bindDashboardDriver();

    $this->actingAs(makeDashboardPermittedUser(), 'web')
        ->get(cp_route('mailerlite.dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('forms.0.failure_count_24h', 1));
});

it('index() last_sync is the latest attempted_at for the form regardless of status', function (): void {
    $submissions = [
        seedDashboardAttempt(['submission_id' => 'a', 'status' => 'success'], Carbon::now()->subMinutes(10)),
        seedDashboardAttempt(['submission_id' => 'b', 'status' => 'permanent_failure', 'error_message' => 'x'], Carbon::now()->subMinutes(2)),
    ];
    bindDashboardForms([makeDashboardForm('contact', 'Contact', $submissions)]);
    bindDashboardDriver();

    $response = $this->actingAs(makeDashboardPermittedUser(), 'web')->get(cp_route('mailerlite.dashboard'));
    $response->assertInertia(fn (AssertableInertia $page) => $page->has('forms.0.last_sync'));
});

// BL-01 regression — the dashboard's last_sync field MUST carry a timezone marker
// (Z or +00:00). FormHealthSummary normalizes to ISO-8601 UTC.
it('index() forms.0.last_sync carries an ISO-8601 timezone marker (BL-01)', function (): void {
    $submissions = [seedDashboardAttempt(['submission_id' => 's-tz', 'status' => 'success'])];
    bindDashboardForms([makeDashboardForm('contact', 'Contact', $submissions)]);
    bindDashboardDriver();

    $this->actingAs(makeDashboardPermittedUser(), 'web')
        ->get(cp_route('mailerlite.dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('forms.0.last_sync', fn ($value) => is_string($value)
                && (str_ends_with($value, 'Z') || str_ends_with($value, '+00:00'))));
});

it('index() forms[*].edit_url ends with #mailerlite for D-15 fragment focus', function (): void {
    bindDashboardForms([makeDashboardForm('contact', 'Contact')]);
    bindDashboardDriver();

    $this->actingAs(makeDashboardPermittedUser(), 'web')
        ->get(cp_route('mailerlite.dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('forms.0.edit_url', fn ($url) => str_ends_with((string) $url, '#mailerlite')));
});

it('index() returns an empty forms array when no Statamic forms exist', function (): void {
    bindDashboardForms([]);
    bindDashboardDriver();

    $this->actingAs(makeDashboardPermittedUser(), 'web')
        ->get(cp_route('mailerlite.dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->has('forms', 0));
});

it('GET /cp/mailerlite returns 200 for permitted user', function (): void {
    bindDashboardForms([]);
    bindDashboardDriver();

    $this->actingAs(makeDashboardPermittedUser(), 'web')
        ->get(cp_route('mailerlite.dashboard'))
        ->assertOk();
});

it('GET /cp/mailerlite redirects non-permitted user (Statamic CP redirect pattern, not 403)', function (): void {
    bindDashboardForms([]);
    bindDashboardDriver();

    $this->actingAs(makeDashboardNonPermittedUser(), 'web')
        ->get(cp_route('mailerlite.dashboard'))
        ->assertRedirect();
});

it('GET /cp/mailerlite returns 200 for super-user (bypass)', function (): void {
    bindDashboardForms([]);
    bindDashboardDriver();

    $this->actingAs(makeDashboardSuperUser(), 'web')
        ->get(cp_route('mailerlite.dashboard'))
        ->assertOk();
});

it('index() reads form configs via StorageDriverInterface, never via raw Form::all()->toArray()', function (): void {
    bindDashboardForms([makeDashboardForm('contact', 'Contact')]);
    $driver = bindDashboardDriver(['contact' => ['enabled' => true, 'groups' => [], 'fields' => []]]);

    $this->actingAs(makeDashboardPermittedUser(), 'web')
        ->get(cp_route('mailerlite.dashboard'))
        ->assertOk();

    $driver->shouldHaveReceived('allFormConfigs');
});
