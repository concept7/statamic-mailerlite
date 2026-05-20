<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

/**
 * Route names in Statamic CP are auto-prefixed with 'statamic.cp.' by the
 * CP route group in vendor/statamic/cms/routes/cp.php (line 157 — the group
 * applies ->name('statamic.cp.')).
 *
 * Our routes/cp.php declares ->name('mailerlite.settings.edit') etc., but
 * Statamic's outer group prepends 'statamic.cp.' giving the full name:
 *   statamic.cp.mailerlite.settings.edit
 *   statamic.cp.mailerlite.settings.update
 *   statamic.cp.mailerlite.settings.test-connection
 *
 * Rule 1 deviation from plan: plan assumed bare route names; verified in tests
 * that Statamic prefixes them. Tests use the correct prefixed names.
 */
it('registers the statamic.cp.mailerlite.settings.edit named route', function (): void {
    expect(Route::has('statamic.cp.mailerlite.settings.edit'))->toBeTrue();
});

it('registers the statamic.cp.mailerlite.settings.update named route', function (): void {
    expect(Route::has('statamic.cp.mailerlite.settings.update'))->toBeTrue();
});

it('registers the statamic.cp.mailerlite.settings.test-connection named route', function (): void {
    expect(Route::has('statamic.cp.mailerlite.settings.test-connection'))->toBeTrue();
});

it('settings.edit route URL is prefixed with /cp/ via Statamic auto-prefix', function (): void {
    $url = route('statamic.cp.mailerlite.settings.edit', [], false);
    expect($url)->toContain('/cp/');
    expect($url)->toContain('/mailerlite/settings');
});

it('settings routes carry the can:configure mailerlite middleware (D-12)', function (): void {
    $route = Route::getRoutes()->getByName('statamic.cp.mailerlite.settings.edit');
    $middleware = $route->middleware();

    expect($middleware)->toContain('can:configure mailerlite');
});

it('test-connection route additionally carries throttle:mailerlite-test-connection (D-11)', function (): void {
    $route = Route::getRoutes()->getByName('statamic.cp.mailerlite.settings.test-connection');
    $middleware = $route->middleware();

    expect($middleware)->toContain('throttle:mailerlite-test-connection');
});

it('settings.edit route uses GET HTTP method', function (): void {
    $route = Route::getRoutes()->getByName('statamic.cp.mailerlite.settings.edit');
    expect($route->methods())->toContain('GET');
});

it('settings.update route uses PATCH HTTP method', function (): void {
    $route = Route::getRoutes()->getByName('statamic.cp.mailerlite.settings.update');
    expect($route->methods())->toContain('PATCH');
});

it('settings.test-connection route uses POST HTTP method', function (): void {
    $route = Route::getRoutes()->getByName('statamic.cp.mailerlite.settings.test-connection');
    expect($route->methods())->toContain('POST');
});

// ─── Plan 04-01: dashboard + activity.show + activity.retry routes ─────────

it('registers the statamic.cp.mailerlite.dashboard named route', function (): void {
    expect(Route::has('statamic.cp.mailerlite.dashboard'))->toBeTrue();
});

it('registers the statamic.cp.mailerlite.activity.show named route', function (): void {
    expect(Route::has('statamic.cp.mailerlite.activity.show'))->toBeTrue();
});

it('registers the statamic.cp.mailerlite.activity.retry named route', function (): void {
    expect(Route::has('statamic.cp.mailerlite.activity.retry'))->toBeTrue();
});

it('dashboard route uses GET HTTP method', function (): void {
    $route = Route::getRoutes()->getByName('statamic.cp.mailerlite.dashboard');
    expect($route->methods())->toContain('GET');
});

it('activity.show route uses GET HTTP method', function (): void {
    $route = Route::getRoutes()->getByName('statamic.cp.mailerlite.activity.show');
    expect($route->methods())->toContain('GET');
});

it('activity.retry route uses POST HTTP method', function (): void {
    $route = Route::getRoutes()->getByName('statamic.cp.mailerlite.activity.retry');
    expect($route->methods())->toContain('POST');
});

it('all three new routes carry the can:configure mailerlite middleware', function (): void {
    foreach (['dashboard', 'activity.show', 'activity.retry'] as $name) {
        $route = Route::getRoutes()->getByName("statamic.cp.mailerlite.{$name}");
        expect($route->middleware())->toContain('can:configure mailerlite');
    }
});

it('activity.retry route additionally carries throttle:mailerlite-retry (D-11)', function (): void {
    $route = Route::getRoutes()->getByName('statamic.cp.mailerlite.activity.retry');
    expect($route->middleware())->toContain('throttle:mailerlite-retry');
});
