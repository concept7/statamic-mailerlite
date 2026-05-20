<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Storage\AddonYamlDriver;
use Concept7\StatamicMailerLite\Storage\StorageDriverInterface;
use Concept7\StatamicMailerLite\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

// MultitenantTestCase bound via tests/Pest.php — this file's tests run with
// Spatie booted by default (tenant_database_connection_name = 'tenant').
// uses(RefreshDatabase) matches the MultitenantTestCaseSmokeTest pattern: it
// runs the migrations (creating the landlord tenants table on the testing
// connection) before MultitenantTestCase's setUp() inserts tenant rows. Without
// it, DatabaseTransactions tries to open a transaction on the 'tenant'
// connection before any tenant has been ->makeCurrent()-ed, hitting the
// placeholder shared.sqlite path that has no file backing it.
uses(RefreshDatabase::class);

it('resolves AddonYamlDriver when Spatie booted AND tenant_database_connection_name is set (TEN-01 DB-delegation branch per D-15)', function (): void {
    // MultitenantTestCase default config — DB connection name is set, so
    // the detector returns StorageMode::SpatieDatabase. Per D-15, that arm
    // resolves to AddonYamlDriver — the addon delegates DB-mode tenant
    // scoping to the host's Statamic settings stack (statamic/eloquent-driver
    // + a tenant-aware settings model).
    $resolved = app(StorageDriverInterface::class);
    expect($resolved)->toBeInstanceOf(AddonYamlDriver::class);
});

it('resolves AddonYamlDriver when Spatie booted AND tenant_database_connection_name is null (TEN-01 File-mode branch per D-16)', function (): void {
    // Override MultitenantTestCase's default mid-test: nullify the connection
    // name so the detector returns StorageMode::SpatieFile. Per D-16, that
    // arm also resolves to AddonYamlDriver — the addon ships no SpatieFileDriver,
    // and pure file-mode multi-tenant Spatie hosts are accepted as a v1.0
    // limitation.
    config()->set('multitenancy.tenant_database_connection_name', null);

    // The driver was already resolved in beforeEach lifecycle; clear the
    // scoped instance so the next resolution re-runs the match().
    $this->app->forgetScopedInstances();

    $resolved = app(StorageDriverInterface::class);
    expect($resolved)->toBeInstanceOf(AddonYamlDriver::class);
});

it('returns the same AddonYamlDriver instance within a single request (scoped() preserved across modes per D-15 + D-16)', function (): void {
    // STOR-03 — scoped() lifecycle still applies in Spatie modes. Two
    // consecutive resolutions in the same test method MUST return the
    // same object identity. AddonYamlDriver is reused per D-15 + D-16.
    $first = app(StorageDriverInterface::class);
    $second = app(StorageDriverInterface::class);
    expect($second)->toBe($first);
});

it('returns a fresh AddonYamlDriver instance after forgetScopedInstances (scoped() reset across job lifecycle)', function (): void {
    // STOR-03 + Phase 1 D-10 + ROADMAP success criterion #5 (Phase 1) +
    // T-TENANT-LEAK-VIA-CONTAINER-CACHE foundation. forgetScopedInstances
    // is what Laravel's kernel calls between queue jobs and HTTP requests.
    // A fresh resolution after the reset MUST produce a new object —
    // even though both old and new instances are AddonYamlDriver per D-15 + D-16,
    // they MUST be distinct instances so per-request state never leaks.
    $first = app(StorageDriverInterface::class);
    $this->app->forgetScopedInstances();
    $second = app(StorageDriverInterface::class);

    expect($second)->not->toBe($first);
    expect($second)->toBeInstanceOf(AddonYamlDriver::class);
});

it('Mode A regression — AddonYamlDriver still resolves on AddonTestCase (TEN-04)', function (): void {
    // Sanity: existing ContainerBindingTest in tests/Storage/ already
    // covers this. Repeating here in the binding-resolution test family
    // documents the contract — the three-branch match() did NOT regress
    // the Yaml arm. With D-15 + D-16, all three arms point at the same
    // driver class, but the regression test still proves the Yaml arm
    // is reachable from AddonTestCase (no Spatie boot).
    //
    // This test runs on AddonTestCase via the per-test ->uses() override
    // (Pest 4 syntax — bypasses the file-level MultitenantTestCase binding
    // declared in tests/Pest.php).
    $resolved = app(StorageDriverInterface::class);
    expect($resolved)->toBeInstanceOf(AddonYamlDriver::class);
})->uses(TestCase::class);
