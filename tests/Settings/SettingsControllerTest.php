<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\MailerLite\Contracts\MailerLiteServiceInterface;
use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteHttpException;
use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteValidationException;
use Concept7\StatamicMailerLite\Storage\Exceptions\MailerLiteStorageException;
use Concept7\StatamicMailerLite\Storage\StorageDriverInterface;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia;
use Statamic\Facades\Role;
use Statamic\Facades\User;

afterEach(function (): void {
    RateLimiter::clear('mailerlite-test-connection');
    Mockery::close();
});

function makePermittedUser(): Statamic\Contracts\Auth\User
{
    $user = User::make()
        ->email('admin+permitted@example.com')
        ->set('name', 'Permitted Admin')
        ->save();
    $role = Role::make()
        ->handle('mailerlite_admin')
        ->title('MailerLite Admin')
        // 'access cp' is required by Statamic's CP Authorize middleware (src/Http/Middleware/CP/Authorize.php).
        // Without it, User::cant('access cp') returns true and the request is rejected
        // before the route-level 'can:configure mailerlite' gate is reached.
        ->addPermission('access cp')
        ->addPermission('configure mailerlite')
        ->save();
    $user->assignRole('mailerlite_admin')->save();

    return $user;
}

function makeSuperUser(): Statamic\Contracts\Auth\User
{
    $user = User::make()
        ->email('super@example.com')
        ->set('name', 'Super')
        ->makeSuper()
        ->save();

    return $user;
}

function makeNonPermittedUser(): Statamic\Contracts\Auth\User
{
    $user = User::make()
        ->email('regular@example.com')
        ->set('name', 'Regular')
        ->save();
    // Grant 'access cp' so the user passes Statamic's base Authorize middleware
    // but is rejected by the route-level 'can:configure mailerlite' gate.
    // Without 'access cp', Statamic's CP\Authorize throws AuthorizationException
    // which renders as a redirect (302) rather than a 403 in the test harness.
    $role = Role::make()
        ->handle('cp_only')
        ->title('CP Only')
        ->addPermission('access cp')
        ->save();
    $user->assignRole('cp_only')->save();

    return $user;
}

// ─── edit() — SET-01 ─────────────────────────────────────────────

it('edit() returns Inertia component MailerLiteSettings with hasApiKey false when no key stored', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('');
    $this->app->instance(StorageDriverInterface::class, $driver);

    $this->actingAs(makePermittedUser(), 'web')
        ->get(cp_route('mailerlite.settings.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('MailerLiteSettings')
            ->where('hasApiKey', false)
            ->has('updateUrl')
            ->has('testConnectionUrl'));
});

it('edit() returns hasApiKey true when a key IS stored', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('some-stored-key-value');
    $this->app->instance(StorageDriverInterface::class, $driver);

    $this->actingAs(makePermittedUser(), 'web')
        ->get(cp_route('mailerlite.settings.edit'))
        ->assertInertia(fn ($page) => $page->where('hasApiKey', true));
});

it('edit() NEVER passes the raw API key in Inertia props (T-API-KEY-IN-INERTIA-PROP)', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('SECRET_KEY_VALUE_12345');
    $this->app->instance(StorageDriverInterface::class, $driver);

    $response = $this->actingAs(makePermittedUser(), 'web')
        ->get(cp_route('mailerlite.settings.edit'));

    $response->assertInertia(fn ($page) => $page
        ->missing('apiKey')
        ->missing('api_key'));
    // Defensive: scan the entire response body for the raw key value.
    expect($response->getContent())->not->toContain('SECRET_KEY_VALUE_12345');
});

// ─── update() — SET-02 ─────────────────────────────────────────────

it('update() persists the API key via driver->saveApiKey on valid input', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('saveApiKey')
        ->with('valid-key-with-at-least-32-characters-long')
        ->once();
    $this->app->instance(StorageDriverInterface::class, $driver);

    // Controller returns JSON (not redirect) — see hotfix 143efcb: XHR re-issues
    // 302 as PATCH per HTTP spec, causing an infinite redirect loop on the Vue
    // Settings page. Statamic.$axios.patch() expects a JSON envelope back.
    $this->actingAs(makePermittedUser(), 'web')
        ->patch(cp_route('mailerlite.settings.update'), [
            'api_key' => 'valid-key-with-at-least-32-characters-long',
        ])
        ->assertOk()
        ->assertExactJson([
            'success' => true,
            'message' => 'Settings saved.',
        ]);
});

it('update() rejects empty API key with validation error', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldNotReceive('saveApiKey');
    $this->app->instance(StorageDriverInterface::class, $driver);

    $this->actingAs(makePermittedUser(), 'web')
        ->patch(cp_route('mailerlite.settings.update'), ['api_key' => ''])
        ->assertSessionHasErrors('api_key');
});

it('update() validation messages NEVER contain the submitted api_key value (T-API-KEY-LEAK-IN-VALIDATION-ERROR)', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldNotReceive('saveApiKey');
    $this->app->instance(StorageDriverInterface::class, $driver);

    // Submit a too-short key — validation rejects with min:32 error.
    $this->actingAs(makePermittedUser(), 'web')
        ->patch(cp_route('mailerlite.settings.update'), ['api_key' => 'TOO_SHORT_LEAKY_VALUE']);

    $errors = session('errors')?->all() ?? [];
    foreach ($errors as $message) {
        expect($message)->not->toContain('TOO_SHORT_LEAKY_VALUE');
    }
});

it('update() driver failure returns GENERIC error JSON (no exception text)', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('saveApiKey')
        ->andThrow(new MailerLiteStorageException('disk full at /var/www — sensitive path leaked'));
    $this->app->instance(StorageDriverInterface::class, $driver);

    // Controller returns JSON 500 (not session flash) — see hotfix 143efcb.
    // The Vue Save handler reads `success: false` + `message` and shows a toast.
    $response = $this->actingAs(makePermittedUser(), 'web')
        ->patch(cp_route('mailerlite.settings.update'), [
            'api_key' => 'valid-key-with-at-least-32-characters-long',
        ]);

    $response
        ->assertStatus(500)
        ->assertExactJson([
            'success' => false,
            'message' => "Couldn't save settings — please try again.",
        ]);

    // Defensive: original exception detail must NOT leak into the JSON envelope.
    $message = $response->json('message');
    expect($message)->not->toContain('disk full');
    expect($message)->not->toContain('/var/www');
});

// ─── testConnection() — SET-03 ─────────────────────────────────────

it('testConnection() returns success JSON when service->ping returns true', function (): void {
    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('ping')->with('test-key-12345')->once()->andReturn(true);
    $this->app->instance(MailerLiteServiceInterface::class, $service);

    $this->actingAs(makePermittedUser(), 'web')
        ->postJson(cp_route('mailerlite.settings.test-connection'), ['api_key' => 'test-key-12345'])
        ->assertOk()
        ->assertExactJson([
            'success' => true,
            'message' => 'Connection successful.',
        ]);
});

it('testConnection() returns invalid-key JSON on MailerLiteValidationException (UI-SPEC verbatim)', function (): void {
    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('ping')->andThrow(new MailerLiteValidationException('SDK said 422', 422));
    $this->app->instance(MailerLiteServiceInterface::class, $service);

    $this->actingAs(makePermittedUser(), 'web')
        ->postJson(cp_route('mailerlite.settings.test-connection'), ['api_key' => 'invalid'])
        ->assertOk()
        ->assertExactJson([
            'success' => false,
            'errorType' => 'validation',
            'message' => 'Invalid API key — double-check the value and try again.',
        ]);
});

it('testConnection() returns http-error JSON on MailerLiteHttpException (UI-SPEC verbatim)', function (): void {
    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('ping')->andThrow(new MailerLiteHttpException('Service Unavailable', 503));
    $this->app->instance(MailerLiteServiceInterface::class, $service);

    $this->actingAs(makePermittedUser(), 'web')
        ->postJson(cp_route('mailerlite.settings.test-connection'), ['api_key' => 'unreachable'])
        ->assertOk()
        ->assertExactJson([
            'success' => false,
            'errorType' => 'http',
            'message' => "Couldn't reach MailerLite — please try again in a moment.",
        ]);
});

// UAT-02 regression — invalid API key arrives at the service as a real
// MailerLite HTTP 401. Phase 02 P02 docblocks claimed only 422 was permanent
// (and routed everything else to MailerLiteHttpException, which Vue rendered
// as "Couldn't reach MailerLite"). Phase 03 UAT-02 amendment re-classifies
// 4xx as MailerLiteValidationException at the service boundary so this
// controller now sees the Validation arm for invalid keys and returns the
// spec'd "Invalid API key" copy.
//
// The controller's catch arms are unchanged in shape; the test simulates
// the exception type the rewritten service now throws for a 401 (carrying
// $code=401, since the addon Validation exception accepts an int code in
// its 3-arg RuntimeException constructor — D-12 service-boundary contract).

it('UAT-02: testConnection() returns invalid-key JSON when service throws MailerLiteValidationException(401) for invalid bearer token', function (): void {
    $service = Mockery::mock(MailerLiteServiceInterface::class);
    // Service-adapter rewrite: MailerLite returns 401 for invalid bearer
    // tokens; translateHttpException() now maps 4xx to MailerLiteValidationException.
    $service->shouldReceive('ping')->andThrow(new MailerLiteValidationException('Unauthorized', 401));
    $this->app->instance(MailerLiteServiceInterface::class, $service);

    $this->actingAs(makePermittedUser(), 'web')
        ->postJson(cp_route('mailerlite.settings.test-connection'), ['api_key' => 'invalid-key-xxx'])
        ->assertOk()
        ->assertExactJson([
            'success' => false,
            'errorType' => 'validation',
            'message' => 'Invalid API key — double-check the value and try again.',
        ]);
});

it('UAT-02: testConnection() returns invalid-key JSON for 403 too (forbidden — same UX class as 401)', function (): void {
    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('ping')->andThrow(new MailerLiteValidationException('Forbidden', 403));
    $this->app->instance(MailerLiteServiceInterface::class, $service);

    $this->actingAs(makePermittedUser(), 'web')
        ->postJson(cp_route('mailerlite.settings.test-connection'), ['api_key' => 'restricted-key'])
        ->assertOk()
        ->assertExactJson([
            'success' => false,
            'errorType' => 'validation',
            'message' => 'Invalid API key — double-check the value and try again.',
        ]);
});

it('testConnection() rate-limits to 5/min/user (D-11 + SET-04)', function (): void {
    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('ping')->andReturn(true);
    $this->app->instance(MailerLiteServiceInterface::class, $service);

    $user = makePermittedUser();

    // First 5 calls — all succeed.
    for ($i = 0; $i < 5; $i++) {
        $this->actingAs($user, 'web')
            ->postJson(cp_route('mailerlite.settings.test-connection'), ['api_key' => 'k'.$i])
            ->assertOk();
    }

    // 6th call — Laravel's throttle middleware returns 429.
    $this->actingAs($user, 'web')
        ->postJson(cp_route('mailerlite.settings.test-connection'), ['api_key' => 'k6'])
        ->assertStatus(429);
});

it('testConnection() never echoes the submitted api_key in any response field (T-API-KEY-LEAK)', function (): void {
    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('ping')->andThrow(new MailerLiteValidationException('SDK said: invalid value abc', 422));
    $this->app->instance(MailerLiteServiceInterface::class, $service);

    $response = $this->actingAs(makePermittedUser(), 'web')
        ->postJson(cp_route('mailerlite.settings.test-connection'), ['api_key' => 'LEAKY_KEY_VALUE_42']);

    expect($response->getContent())->not->toContain('LEAKY_KEY_VALUE_42');
});

it('testConnection() returns empty-key JSON when api_key is empty string', function (): void {
    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldNotReceive('ping');
    $this->app->instance(MailerLiteServiceInterface::class, $service);

    $this->actingAs(makePermittedUser(), 'web')
        ->postJson(cp_route('mailerlite.settings.test-connection'), ['api_key' => ''])
        ->assertOk()
        ->assertExactJson([
            'success' => false,
            'errorType' => 'empty-key',
            'message' => 'Enter an API key first.',
        ]);
});

// ─── permission gate — SET-05 ──────────────────────────────────────

it('rejects users without configure mailerlite permission (Statamic redirects to CP index)', function (): void {
    $response = $this->actingAs(makeNonPermittedUser(), 'web')
        ->get(cp_route('mailerlite.settings.edit'));

    // Statamic's RendersControlPanelExceptions trait (src/Exceptions/Concerns/RendersControlPanelExceptions.php)
    // overrides the default Laravel 403 response: when an AuthorizationException is caught on a
    // non-JSON CP request, Statamic redirects the user to the CP index (/cp) with an error flash
    // instead of returning a plain 403. This is the correct Statamic behaviour — accepted as-is.
    //
    // The important security contract is: the user CANNOT access the settings page.
    // We verify this with ->assertRedirect() (not ->assertForbidden()) for Statamic compatibility.
    $response->assertRedirect(); // Redirected away — access denied (Statamic CP redirect pattern)
});

it('super-user bypasses permission gate via Gate::after (RESEARCH Pattern 4)', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('');
    $this->app->instance(StorageDriverInterface::class, $driver);

    $this->actingAs(makeSuperUser(), 'web')
        ->get(cp_route('mailerlite.settings.edit'))
        ->assertOk();
});

it('redirects unauthenticated requests to the CP login page', function (): void {
    // No actingAs() — Statamic's CP middleware redirects to login.
    $this->get(cp_route('mailerlite.settings.edit'))
        ->assertRedirect(); // Statamic redirects to /cp/auth/login or equivalent
});
