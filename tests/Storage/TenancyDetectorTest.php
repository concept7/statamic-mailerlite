<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Storage\StorageMode;
use Concept7\StatamicMailerLite\Storage\TenancyDetector;
use Spatie\Multitenancy\Multitenancy;
use Spatie\Multitenancy\MultitenancyServiceProvider;
use Spatie\Multitenancy\Tasks\SwitchTenantDatabaseTask;

// File-level binding: AddonTestCase (default from tests/Pest.php) — all tests in this file.
// Tests that need the Spatie provider manually register it in-process to avoid
// the Pest 4 catch-all binding conflict that prevents per-file class overrides for
// existing files under a directory-level uses() binding.

it('detects Yaml mode when MultitenancyServiceProvider is not booted (Mode A)', function () {
    // RESEARCH §Detector Heuristic Recommendation §Mode A path:
    //   AddonTestCase does NOT register MultitenancyServiceProvider, so
    //   `app()->bound(Multitenancy::class)` returns false → resolveStorageMode()
    //   returns StorageMode::Yaml.
    //
    // The previous version of this test asserted `class_exists(Multitenancy::class)
    // === false`. That sanity-check broke once Plan 01 added spatie/laravel-multitenancy
    // to require-dev (autoloader now sees the class in every test). The semantic
    // intent — "Mode A returns Yaml" — is preserved without the now-incorrect
    // class_exists guard. The Plan 02 detector uses app()->bound() precisely so
    // this test path stays meaningful with the package autoloaded.
    expect(TenancyDetector::resolveStorageMode())->toBe(StorageMode::Yaml);
});

it('detects SpatieDatabase mode when Spatie booted AND tenant_database_connection_name is set', function () {
    // Manually register MultitenancyServiceProvider to simulate Spatie being wired up.
    // Plan 02 deviation: Pest 4 catch-all directory binding prevents per-file class
    // overrides for existing test files. In-process provider registration is the
    // alternative that avoids the TestCaseAlreadyInUse conflict.
    config()->set('multitenancy.tenant_database_connection_name', 'tenant');
    config()->set('multitenancy.switch_tenant_tasks', [SwitchTenantDatabaseTask::class]);
    app()->register(MultitenancyServiceProvider::class);

    expect(app()->bound(Multitenancy::class))->toBeTrue();
    expect(config('multitenancy.tenant_database_connection_name'))->not->toBeNull();
    expect(TenancyDetector::resolveStorageMode())->toBe(StorageMode::SpatieDatabase);
});

it('detects SpatieFile mode when Spatie booted AND tenant_database_connection_name is null', function () {
    // Register Spatie provider but keep tenant_database_connection_name null (default).
    // app()->bound() returns true after registration, config stays null → SpatieFile.
    config()->set('multitenancy.tenant_database_connection_name', null);
    config()->set('multitenancy.switch_tenant_tasks', [SwitchTenantDatabaseTask::class]);
    app()->register(MultitenancyServiceProvider::class);

    expect(app()->bound(Multitenancy::class))->toBeTrue();
    expect(config('multitenancy.tenant_database_connection_name'))->toBeNull();
    expect(TenancyDetector::resolveStorageMode())->toBe(StorageMode::SpatieFile);
});

it('never throws — all three branches are pure returns', function () {
    // Sanity: the resolver returns a StorageMode enum case in every code path.
    // Phase 1 Task 02's earlier `throw new LogicException` arm is permanently
    // gone — Plan 02 made the detector total over the storage-mode space.
    expect(fn () => TenancyDetector::resolveStorageMode())->not->toThrow(Throwable::class);
    expect(TenancyDetector::resolveStorageMode())->toBeInstanceOf(StorageMode::class);
});
