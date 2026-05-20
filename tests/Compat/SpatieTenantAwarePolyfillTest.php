<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Sync\SyncSubscriberJob;

it('declares Spatie\\Multitenancy\\Jobs\\TenantAware via the polyfill (no autoload trigger)', function (): void {
    // interface_exists check WITHOUT autoload — proves the interface is
    // either already declared by the real package OR by the polyfill's
    // eval() side-effect. Both outcomes satisfy TEN-04.
    expect(interface_exists('Spatie\\Multitenancy\\Jobs\\TenantAware', false))->toBeTrue();
});

it('loads SyncSubscriberJob class without an autoload fatal', function (): void {
    // The defended invariant: PHP must be able to resolve
    // `implements ShouldQueue, TenantAware` at SyncSubscriberJob class-load time.
    // class_exists() with autoload=true would throw the fatal if the
    // interface were missing — by asserting it returns true here, we prove
    // the polyfill (or real Spatie) makes class loading safe.
    expect(class_exists(SyncSubscriberJob::class))->toBeTrue();
});

it('polyfill file is registered in composer autoload_files manifest', function (): void {
    // Sanity check that the composer.json change (Task 1) was actually
    // dump-autoloaded. The generated vendor/composer/autoload_files.php
    // is a returned array of file paths; the polyfill path must appear.
    $autoloadFiles = require __DIR__.'/../../vendor/composer/autoload_files.php';

    $polyfillPresent = collect($autoloadFiles)->contains(function (string $path): bool {
        return str_ends_with(str_replace('\\', '/', $path), 'src/Compat/spatie-tenant-aware-polyfill.php');
    });

    expect($polyfillPresent)->toBeTrue();
});

it('polyfilled TenantAware is structurally equivalent to a marker interface (zero methods)', function (): void {
    // Defensive — if Spatie ever adds methods to TenantAware, the polyfill
    // becomes incomplete and this test fails, signalling the polyfill needs
    // updating. Spatie v4.1.1 ships an empty marker; v4.x is the addon's
    // current floor.
    $reflection = new ReflectionClass(\Spatie\Multitenancy\Jobs\TenantAware::class);
    expect($reflection->getMethods())->toBe([]);
});
