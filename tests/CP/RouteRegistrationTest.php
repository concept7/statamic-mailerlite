<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

/**
 * Route names in Statamic CP are auto-prefixed with 'statamic.cp.' by the
 * CP route group in vendor/statamic/cms/routes/cp.php (line 157 — the group
 * applies ->name('statamic.cp.')).
 *
 * Our routes/cp.php declares ->name('mailerlite.dashboard') etc., but
 * Statamic's outer group prepends 'statamic.cp.' giving the full name:
 *   statamic.cp.mailerlite.dashboard
 *   statamic.cp.mailerlite.activity.show
 *   statamic.cp.mailerlite.activity.retry
 *
 * Settings UI is registered separately via the Statamic native addon-settings
 * blueprint (resources/blueprints/settings.yaml) and lives under Statamic's
 * own Tools → Addons URL — no /cp/mailerlite/settings route here.
 */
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

it('all addon routes carry the can:configure mailerlite middleware', function (): void {
    foreach (['dashboard', 'activity.show', 'activity.retry'] as $name) {
        $route = Route::getRoutes()->getByName("statamic.cp.mailerlite.{$name}");
        expect($route->middleware())->toContain('can:configure mailerlite');
    }
});

it('activity.retry route additionally carries throttle:mailerlite-retry (D-11)', function (): void {
    $route = Route::getRoutes()->getByName('statamic.cp.mailerlite.activity.retry');
    expect($route->middleware())->toContain('throttle:mailerlite-retry');
});

it('addon does NOT register a custom mailerlite.settings.* route (uses Statamic native settings)', function (): void {
    expect(Route::has('statamic.cp.mailerlite.settings.edit'))->toBeFalse();
    expect(Route::has('statamic.cp.mailerlite.settings.update'))->toBeFalse();
    expect(Route::has('statamic.cp.mailerlite.settings.test-connection'))->toBeFalse();
});
