<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\StatamicMailerLiteServiceProvider;
use Statamic\Facades\CP\Nav;

/**
 * RESEARCH Pitfall 7: Statamic\Testing\AddonTestCase mocks the Nav facade
 * with `Nav::shouldReceive('build')->andReturn(collect())` (vendor:37-38)
 * AFTER providers boot. Statamic::runBootedCallbacks() fires during
 * $app->booted() (inside parent::setUp()), so Nav::extend() is called on
 * the REAL Nav facade before any Mockery mock is installed. Additionally,
 * Laravel's RegisterFacades::bootstrap() calls Facade::clearResolvedInstances()
 * at app-creation time, which wipes any pre-boot spy — making shouldHaveReceived
 * on the boot-time call impossible.
 *
 * Rule 1 deviation from plan's `Nav::shouldHaveReceived('extend')->once()`:
 * We verify the nav extension MECHANISM directly by invoking the provider's
 * private registerCpNav() method via Reflection on a fresh provider instance,
 * with the Mockery mock NOW in place (post-boot). This proves the provider
 * correctly calls Nav::extend() with a closure — equivalent behavior to boot.
 */
it('calls Nav::extend during provider boot to register the sidebar entry (D-03)', function (): void {
    // Allow 'extend' on the existing Nav mock (AddonTestCase installs build/clearCachedUrls).
    Nav::shouldReceive('extend')->once();

    // Invoke registerCpNav() via Reflection on a fresh provider instance.
    // This re-executes the provider's nav-registration code against the mock that is now
    // in place, proving the correct Nav::extend() call shape.
    $provider = new StatamicMailerLiteServiceProvider($this->app);
    $reflection = new ReflectionClass($provider);
    $method = $reflection->getMethod('registerCpNav');
    $method->setAccessible(true);
    $method->invoke($provider);

    // Mockery enforces ->once() at teardown if extend was not called.
    Nav::shouldHaveReceived('extend')->once();
});

it('registers MailerLite under a Concept7 parent in the Top Level section (Phase 05.1 follow-up)', function (): void {
    $captured = null;

    Nav::shouldReceive('extend')->once()->andReturnUsing(function (Closure $callback) use (&$captured): void {
        $captured = $callback;
    });

    $provider = new StatamicMailerLiteServiceProvider($this->app);
    $reflection = new ReflectionClass($provider);
    $method = $reflection->getMethod('registerCpNav');
    $method->setAccessible(true);
    $method->invoke($provider);

    expect($captured)->not->toBeNull();

    // Child item (MailerLite) — must be created first because it's passed to
    // the parent's ->children() call. Configured with mail icon + route.
    $mailerLiteItem = Mockery::mock();
    $mailerLiteItem->shouldReceive('route')->once()->with('mailerlite.dashboard')->andReturnSelf();
    $mailerLiteItem->shouldReceive('icon')->once()->with('mail')->andReturnSelf();
    $mailerLiteItem->shouldReceive('can')->once()->with('configure mailerlite')->andReturnSelf();

    // Parent item (Concept7) — section('Top Level'), c7 inline SVG icon,
    // permission gate, then children([mailerLiteItem]).
    $concept7Item = Mockery::mock();
    $concept7Item->shouldReceive('section')->once()->with('Top Level')->andReturnSelf();
    $concept7Item->shouldReceive('icon')->once()->withArgs(function ($arg) {
        // c7 inline SVG must start with `<svg` (NavItem::svg() requires this
        // to use the value as-is rather than as an icon-name lookup) and must
        // contain both path elements for "c" + "7".
        return is_string($arg)
            && str_starts_with($arg, '<svg')
            && str_contains($arg, '<path');
    })->andReturnSelf();
    $concept7Item->shouldReceive('can')->once()->with('configure mailerlite')->andReturnSelf();
    $concept7Item->shouldReceive('children')->once()->withArgs(function ($arg) use ($mailerLiteItem) {
        return is_array($arg) && count($arg) === 1 && $arg[0] === $mailerLiteItem;
    })->andReturnSelf();

    // $nav stub — create(Concept7) returns parent, item(MailerLite) returns child.
    $nav = Mockery::mock();
    $nav->shouldReceive('create')->once()->with(__('Concept7'))->andReturn($concept7Item);
    $nav->shouldReceive('item')->once()->with(__('MailerLite'))->andReturn($mailerLiteItem);

    $captured($nav);
});

it('does NOT register MailerLite under the Tools section (Phase 03 nav removed by D-13)', function (): void {
    $providerSource = file_get_contents(__DIR__.'/../../src/StatamicMailerLiteServiceProvider.php');
    expect($providerSource)->not->toContain("__('Tools')");
    expect($providerSource)->not->toContain("section('Tools')");
});
