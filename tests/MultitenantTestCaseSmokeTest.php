<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Spatie\Multitenancy\Models\Tenant;
use Spatie\Multitenancy\Multitenancy;

uses(RefreshDatabase::class);

it('boots MultitenancyServiceProvider — Multitenancy class is bound in container', function () {
    // Wave 0 smoke check #1: Spatie's provider booted, container has the binding.
    // app()->bound() (NOT class_exists) is the canonical signal Plan 02's
    // refined TenancyDetector uses. RESEARCH §Detector Heuristic Recommendation.
    expect(app()->bound(Multitenancy::class))->toBeTrue();
});

it('creates two tenants in landlord DB with file-backed sqlite paths', function () {
    // Wave 0 smoke check #2: setUp() inserted two rows, paths look right.
    expect($this->tenantA)->toBeInstanceOf(Tenant::class);
    expect($this->tenantB)->toBeInstanceOf(Tenant::class);
    expect($this->tenantA->getKey())->not->toBe($this->tenantB->getKey());
    expect($this->tenantA->database)->toContain('tenant_a.sqlite');
    expect($this->tenantB->database)->toContain('tenant_b.sqlite');
    expect(file_exists($this->tenantA->database))->toBeTrue();
    expect(file_exists($this->tenantB->database))->toBeTrue();
});

it('migrates mailerlite_activity_log table on each tenant DB', function () {
    // Wave 0 smoke check #3: setUp()->tenant->execute(artisan migrate --path=tenant/)
    // actually creates the table on the tenant connection — proves the migration
    // split (Task 1) and the tenant/ directory load wiring (MultitenantTestCase setUp)
    // are correctly wired together.
    $this->tenantA->execute(function (): void {
        expect(Schema::connection('tenant')->hasTable('mailerlite_activity_log'))->toBeTrue();
    });

    $this->tenantB->execute(function (): void {
        expect(Schema::connection('tenant')->hasTable('mailerlite_activity_log'))->toBeTrue();
    });
});

it('preserves tenant DB schema across multiple makeCurrent / execute calls — file-backed survives DB::purge', function () {
    // Wave 0 smoke check #4: Pitfall 5 verification. SwitchTenantDatabaseTask
    // calls DB::purge() on the tenant connection. With :memory: the schema
    // would be wiped between makeCurrent() calls. With file-backed it persists.
    $this->tenantA->execute(function (): void {
        expect(Schema::connection('tenant')->hasTable('mailerlite_activity_log'))->toBeTrue();
    });

    // Switch to B, then back to A — schema must STILL be there on A.
    $this->tenantB->execute(function (): void {
        expect(Schema::connection('tenant')->hasTable('mailerlite_activity_log'))->toBeTrue();
    });

    $this->tenantA->execute(function (): void {
        // If this fails with "no such table", file-backed is broken or
        // SwitchTenantDatabaseTask is not actually configured.
        expect(Schema::connection('tenant')->hasTable('mailerlite_activity_log'))->toBeTrue();
    });
});

it('isolates tenant_id values — Tenant A and Tenant B have distinct primary keys', function () {
    // Wave 0 smoke check #5: distinct PKs are the foundation of every later
    // tenant-isolation test (Plans 06, 07, 08). If they collide, every test
    // downstream is invalid.
    expect($this->tenantA->getKey())->toBeInt();
    expect($this->tenantB->getKey())->toBeInt();
    expect($this->tenantA->getKey())->not->toBe($this->tenantB->getKey());
});
