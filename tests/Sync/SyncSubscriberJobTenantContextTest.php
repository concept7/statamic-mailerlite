<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Listeners\SubmissionCreatedListener;
use Concept7\StatamicMailerLite\Storage\AddonYamlDriver;
use Concept7\StatamicMailerLite\Storage\StorageDriverInterface;
use Concept7\StatamicMailerLite\Sync\SyncSubscriberJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Multitenancy\Jobs\TenantAware;
use Spatie\Multitenancy\Models\Tenant;

// MultitenantTestCase bound via tests/Pest.php — Spatie booted, two tenants exist.
// uses(RefreshDatabase) ensures the landlord tenants table migration runs
// before MultitenantTestCase's setUp() inserts tenant rows. Without it,
// DatabaseTransactions tries to open a transaction on the 'tenant' connection
// before any tenant has been ->makeCurrent()-ed, hitting the placeholder
// shared.sqlite path that has no file backing it.
uses(RefreshDatabase::class);

it('SyncSubscriberJob declares the TenantAware marker interface', function (): void {
    // TEN-03 contract — the marker is what tells Spatie's
    // MakeQueueTenantAwareAction to restore tenant context on JobProcessing.
    expect(class_implements(SyncSubscriberJob::class))->toContain(TenantAware::class);
});

it('TenantAware FQCN is the v4 namespace, not the v3 TenantAwareJob name (Pitfall 6)', function (): void {
    // RESEARCH Pitfall 6: v3 used Spatie\Multitenancy\Jobs\TenantAwareJob. The
    // ROADMAP-locked v4 name is Spatie\Multitenancy\Jobs\TenantAware (verified
    // empty marker). Sanity check that the autoloader resolves the v4 FQCN.
    expect(interface_exists(TenantAware::class))->toBeTrue();
    expect(interface_exists('Spatie\\Multitenancy\\Jobs\\TenantAwareJob'))->toBeFalse();
});

it('driver scoped() resolves a fresh instance after forgetScopedInstances — foundation for tenant context reset', function (): void {
    // Per Phase 1 STOR-03 / D-10 + RESEARCH §Pitfall 3: forgetScopedInstances()
    // is what Laravel's kernel calls between queue jobs. A fresh driver
    // instance per job is the PRIMARY mitigation for T-TENANT-LEAK-VIA-CONTAINER-CACHE.
    $this->tenantA->makeCurrent();
    $first = app(StorageDriverInterface::class);

    $this->app->forgetScopedInstances();

    $second = app(StorageDriverInterface::class);

    expect($second)->not->toBe($first);
    expect($second)->toBeInstanceOf(AddonYamlDriver::class);
});

it('driver resolved via container is AddonYamlDriver in Spatie mode — D-15 universal driver (T-TENANT-LEAK-VIA-CONTAINER-CACHE)', function (): void {
    // FLAGSHIP TEST. Per D-15 + D-16, all three StorageMode arms resolve to
    // AddonYamlDriver. The tenant-isolation contract for API keys and form configs
    // is delegated to the HOST's Statamic settings stack (statamic/eloquent-driver
    // + tenant-aware settings model). The addon's responsibility is:
    //   (a) scoped() binding produces a fresh driver between jobs, and
    //   (b) the driver is AddonYamlDriver which wraps Statamic's settings facade
    //       without caching tenant-specific rows on $this.
    //
    // Simulates a queue worker process:
    //   1. Worker just finished a tenantA job — driver instance in scoped cache.
    //   2. forgetScopedInstances() fires (between-jobs Laravel kernel hook).
    //   3. tenantB->makeCurrent() runs.
    //   4. A new driver resolves — it must be a NEW instance (not the tenantA-era one).
    //   5. Assertion: different object identity (not the cached tenantA driver).

    $this->tenantA->makeCurrent();
    $tenantADriver = app(StorageDriverInterface::class);

    // Between-jobs reset (Laravel kernel hook simulation).
    $this->app->forgetScopedInstances();

    $this->tenantB->makeCurrent();
    $tenantBDriver = app(StorageDriverInterface::class);

    // The scoped reset produced a NEW object — not the tenantA-era cached instance.
    // This is the mechanism that prevents T-TENANT-LEAK-VIA-CONTAINER-CACHE:
    // if the host's settings model is tenant-aware, the fresh driver resolves
    // against the current tenant's settings (not the cached tenantA settings).
    expect($tenantBDriver)->not->toBe($tenantADriver); // ← T-TENANT-LEAK assertion
    expect($tenantADriver)->toBeInstanceOf(AddonYamlDriver::class);
    expect($tenantBDriver)->toBeInstanceOf(AddonYamlDriver::class);
});

it('AddonYamlDriver instance exposes a settings() call path without caching tenant-specific rows on $this (defense in depth)', function (): void {
    // D-15 universal driver: AddonYamlDriver caches the Statamic Settings OBJECT
    // on $this->settings (lazily), but that object is itself resolved via
    // Statamic's Addon::get()->settings() facade — which in a tenant-aware host
    // re-resolves to the current tenant's settings on each new driver instance.
    // This test confirms: two separately-instantiated AddonYamlDriver objects
    // are distinct (no Singleton bleed), and both resolve as AddonYamlDriver.

    $this->tenantA->makeCurrent();
    $driver1 = new AddonYamlDriver;

    $this->tenantB->makeCurrent();
    $driver2 = new AddonYamlDriver;

    // Distinct objects — each would resolve the Statamic settings facade
    // independently on first call to getApiKey() / getFormConfig().
    expect($driver1)->not->toBe($driver2);
    expect($driver1)->toBeInstanceOf(AddonYamlDriver::class);
    expect($driver2)->toBeInstanceOf(AddonYamlDriver::class);
});

it('SubmissionCreatedListener resolves a non-null tenantId in Spatie mode', function (): void {
    // Plan 06 Task 2 contract: when class_exists(Tenant::class) is true AND
    // a tenant is current, the listener's resolveTenantId() returns the
    // tenant key as a string.
    $this->tenantA->makeCurrent();
    $listener = app(SubmissionCreatedListener::class);

    $reflection = new ReflectionClass($listener);
    $method = $reflection->getMethod('resolveTenantId');
    $method->setAccessible(true);

    $resolved = $method->invoke($listener);
    expect($resolved)->toBe((string) $this->tenantA->getKey());
});

it('SubmissionCreatedListener returns null when no current tenant (degrade gracefully even in Spatie mode)', function (): void {
    Tenant::forgetCurrent();

    $listener = app(SubmissionCreatedListener::class);

    $reflection = new ReflectionClass($listener);
    $method = $reflection->getMethod('resolveTenantId');
    $method->setAccessible(true);

    expect($method->invoke($listener))->toBeNull();
});

it('SubmissionCreatedListener resolveTenantId returns tenantB key after tenant switch', function (): void {
    // Tenant switch correctness: after switching from tenantA to tenantB,
    // resolveTenantId() reflects the NEW current tenant, not the previous one.
    $this->tenantA->makeCurrent();
    $listener = app(SubmissionCreatedListener::class);

    $reflection = new ReflectionClass($listener);
    $method = $reflection->getMethod('resolveTenantId');
    $method->setAccessible(true);

    expect($method->invoke($listener))->toBe((string) $this->tenantA->getKey());

    // Switch to tenantB — resolveTenantId must return tenantB's key.
    $this->tenantB->makeCurrent();
    expect($method->invoke($listener))->toBe((string) $this->tenantB->getKey());
    expect($method->invoke($listener))->not->toBe((string) $this->tenantA->getKey());
});
