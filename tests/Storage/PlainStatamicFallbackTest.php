<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Activity\ActivityLogger;
use Concept7\StatamicMailerLite\MailerLite\Contracts\MailerLiteServiceInterface;
use Concept7\StatamicMailerLite\Storage\AddonYamlDriver;
use Concept7\StatamicMailerLite\Storage\StorageDriverInterface;
use Concept7\StatamicMailerLite\Storage\StorageMode;
use Concept7\StatamicMailerLite\Storage\TenancyDetector;

// AddonTestCase (no Spatie boot) — verifies TEN-04 graceful fallback.
// spatie/laravel-multitenancy IS available (require-dev per D-11) but its
// MultitenancyServiceProvider is NOT registered in AddonTestCase, so
// app()->bound(Multitenancy::class) returns false → detector returns Yaml.

it('detector returns StorageMode::Yaml when MultitenancyServiceProvider is not registered (TEN-04)', function (): void {
    // The fundamental assertion: even though the spatie package is autoloaded
    // (it's in require-dev), the addon must NOT route to a Spatie branch
    // unless the provider is actively bound. This is the D-13 detector
    // heuristic at work — app()->bound() not class_exists().
    $mode = TenancyDetector::resolveStorageMode();
    expect($mode)->toBe(StorageMode::Yaml);
});

it('app(StorageDriverInterface::class) resolves to AddonYamlDriver on plain Statamic hosts (TEN-04)', function (): void {
    // The container resolution end-to-end check. Phase 1's match() arm
    // for StorageMode::Yaml stays the dominant code path on Mode A hosts.
    $resolved = app(StorageDriverInterface::class);
    expect($resolved)->toBeInstanceOf(AddonYamlDriver::class);
});

it('addon boots without missing-class errors when MultitenancyServiceProvider is absent (TEN-04 boot safety)', function (): void {
    // The addon's own ServiceProvider runs in every test (Statamic addon
    // boot machinery). If it referenced Spatie classes during boot, the
    // class-loader would not crash (autoloader sees the package), but
    // any provider methods that called Multitenancy::current() etc. without
    // an app()->bound() guard would fail at runtime once the addon was
    // actually used. This test asserts the addon's services resolve
    // cleanly — a structural guarantee that no Mode A code path silently
    // requires Spatie.
    expect(fn () => app(MailerLiteServiceInterface::class))
        ->not->toThrow(Throwable::class);

    expect(fn () => app(ActivityLogger::class))
        ->not->toThrow(Throwable::class);

    expect(fn () => app(StorageDriverInterface::class))
        ->not->toThrow(Throwable::class);
});
