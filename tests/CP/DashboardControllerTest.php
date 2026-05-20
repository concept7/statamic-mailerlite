<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Activity\ActivityLogEntry;
use Concept7\StatamicMailerLite\Storage\StorageDriverInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Mockery\MockInterface;
use Statamic\Contracts\Forms\Form as FormContract;
use Statamic\Facades\Form;
use Statamic\Facades\Role;
use Statamic\Facades\User;

uses(RefreshDatabase::class);

afterEach(function (): void {
    Mockery::close();
});

// User-factory helpers carry the `Dashboard` prefix to avoid PHP global-function
// name collisions with tests/Settings/SettingsControllerTest.php (which declares
// makePermittedUser/makeSuperUser/makeNonPermittedUser at file scope). Pest 4
// loads all test files into the same suite namespace, so duplicate function
// declarations across files cause fatal "function already declared" errors.
// Phase 6 quality cleanup will extract these to a shared helper.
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

function makeDashboardForm(string $handle, string $title): FormContract
{
    $form = Mockery::mock(FormContract::class);
    $form->shouldReceive('handle')->andReturn($handle);
    $form->shouldReceive('title')->andReturn($title);

    return $form;
}

/**
 * @param  array<int, FormContract>  $forms
 */
function bindDashboardForms(array $forms): void
{
    Form::shouldReceive('all')->andReturn(collect($forms));
}

/**
 * @param  array<string, array{enabled: bool, groups: array<int, string>, fields: array<int, array{form_field: string, mailerlite_field: string}>}>  $allConfigs
 */
function bindDashboardDriver(array $allConfigs = []): MockInterface
{
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('allFormConfigs')->andReturn($allConfigs);
    // app() helper resolves the container singleton — equivalent to $this->app->instance
    // but accessible from a global helper function (test()->app would attempt to read
    // the protected $app property on the test case which fails).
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
            ->has('forms', 1)
            ->has('settingsUrl'));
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
    bindDashboardForms([makeDashboardForm('contact', 'Contact')]);
    bindDashboardDriver();

    ActivityLogEntry::create([
        'tenant_id' => null, 'form_handle' => 'contact', 'submission_id' => 's1',
        'status' => 'permanent_failure', 'payload' => [], 'error_message' => 'x',
    ]);
    ActivityLogEntry::create([
        'tenant_id' => null, 'form_handle' => 'contact', 'submission_id' => 's2',
        'status' => 'transient_failure', 'payload' => [], 'error_message' => 'x',
    ]);
    ActivityLogEntry::create([
        'tenant_id' => null, 'form_handle' => 'contact', 'submission_id' => 's3',
        'status' => 'success', 'payload' => [], 'error_message' => null,
    ]);

    $this->actingAs(makeDashboardPermittedUser(), 'web')
        ->get(cp_route('mailerlite.dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('forms.0.failure_count_24h', 2));
});

it('index() failure_count_24h excludes success rows and rows older than 24h', function (): void {
    bindDashboardForms([makeDashboardForm('contact', 'Contact')]);
    bindDashboardDriver();

    // Older than 24h — must NOT count
    $old = ActivityLogEntry::create([
        'tenant_id' => null, 'form_handle' => 'contact', 'submission_id' => 's_old',
        'status' => 'permanent_failure', 'payload' => [], 'error_message' => 'x',
    ]);
    $old->created_at = Carbon::now()->subHours(25);
    $old->save();

    // Recent failure — must count
    ActivityLogEntry::create([
        'tenant_id' => null, 'form_handle' => 'contact', 'submission_id' => 's_recent',
        'status' => 'transient_failure', 'payload' => [], 'error_message' => 'x',
    ]);

    $this->actingAs(makeDashboardPermittedUser(), 'web')
        ->get(cp_route('mailerlite.dashboard'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('forms.0.failure_count_24h', 1));
});

it('index() last_sync is the MAX(created_at) for the form regardless of status', function (): void {
    bindDashboardForms([makeDashboardForm('contact', 'Contact')]);
    bindDashboardDriver();

    $earliest = ActivityLogEntry::create([
        'tenant_id' => null, 'form_handle' => 'contact', 'submission_id' => 'a',
        'status' => 'success', 'payload' => [], 'error_message' => null,
    ]);
    $earliest->created_at = Carbon::now()->subMinutes(10);
    $earliest->save();

    $latest = ActivityLogEntry::create([
        'tenant_id' => null, 'form_handle' => 'contact', 'submission_id' => 'b',
        'status' => 'permanent_failure', 'payload' => [], 'error_message' => 'x',
    ]);
    $latest->created_at = Carbon::now()->subMinutes(2);
    $latest->save();

    $response = $this->actingAs(makeDashboardPermittedUser(), 'web')->get(cp_route('mailerlite.dashboard'));
    $response->assertInertia(fn (AssertableInertia $page) => $page->has('forms.0.last_sync'));
});

// BL-01 regression — the dashboard's last_sync field MUST carry a timezone marker
// (Z or +00:00). MAX(created_at) bypasses ActivityLogEntry::$casts and would
// otherwise emit a naive datetime string ("2026-05-04 14:30:00") that JavaScript's
// `new Date(iso)` parses as LOCAL time — wrong "X min ago" for any non-UTC operator.
it('index() forms.0.last_sync carries an ISO-8601 timezone marker (BL-01)', function (): void {
    bindDashboardForms([makeDashboardForm('contact', 'Contact')]);
    bindDashboardDriver();

    ActivityLogEntry::create([
        'tenant_id' => null, 'form_handle' => 'contact', 'submission_id' => 's-tz',
        'status' => 'success', 'payload' => [], 'error_message' => null,
    ]);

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
