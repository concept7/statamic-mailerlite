<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Activity\ActivityLogEntry;
use Concept7\StatamicMailerLite\Storage\StorageMode;
use Concept7\StatamicMailerLite\Storage\TenancyDetector;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('routes ActivityLogEntry queries to the tenant connection in SpatieDatabase mode (TEN-02)', function (): void {
    // MultitenantTestCase default config — tenant_database_connection_name = 'tenant'.
    // The detector returns SpatieDatabase. The override should produce 'tenant'.
    expect(TenancyDetector::resolveStorageMode())->toBe(StorageMode::SpatieDatabase);

    $entry = new ActivityLogEntry;
    expect($entry->getConnectionName())->toBe('tenant');

    // Eloquent's query builder uses getConnectionName() to resolve the actual
    // PDO connection. The query connection's name should match.
    $this->tenantA->makeCurrent();
    expect(ActivityLogEntry::query()->getConnection()->getName())->toBe('tenant');
});

it('routes ActivityLogEntry queries to the default connection in SpatieFile mode', function (): void {
    // Override mid-test: nullify the tenant DB connection name. The detector
    // now returns SpatieFile (Plan 02 second-level discrimination). The
    // override falls back to config('database.default') = 'testing'.
    config()->set('multitenancy.tenant_database_connection_name', null);

    expect(TenancyDetector::resolveStorageMode())->toBe(StorageMode::SpatieFile);

    $entry = new ActivityLogEntry;
    expect($entry->getConnectionName())->toBe(config('database.default'));
});

it('falls back to default connection when SpatieDatabase mode but tenant_database_connection_name is unexpectedly non-string (defense in depth)', function (): void {
    // The detector recently returned SpatieDatabase (config was set), but
    // by the time getConnectionName() runs, something has corrupted the
    // multitenancy config. Defense in depth: fall back to default rather
    // than crash with a null-connection-name Eloquent error.
    config()->set('multitenancy.tenant_database_connection_name', 12345); // numeric, not string

    // Detector still returns SpatieDatabase (it checks `!== null`):
    expect(TenancyDetector::resolveStorageMode())->toBe(StorageMode::SpatieDatabase);

    // Override falls back to default because is_string($value) is false:
    $entry = new ActivityLogEntry;
    expect($entry->getConnectionName())->toBe(config('database.default'));
});

it('two-tenant aware: same model class queries route to different physical DBs based on current tenant (TEN-02 DB-level enforcement)', function (): void {
    // The flagship of Plan 07: a single ActivityLogEntry model class, with
    // queries running under tenantA, hits tenantA's DB; under tenantB, hits
    // tenantB's DB. Spatie's SwitchTenantDatabaseTask mutates the 'tenant'
    // connection's database path on makeCurrent(); the model's
    // getConnectionName() returns 'tenant' (same logical connection name in
    // both tenant contexts), but the underlying PDO routes differ.

    // Insert a row under tenantA.
    $this->tenantA->execute(function (): void {
        ActivityLogEntry::create([
            'tenant_id' => (string) $this->tenantA->getKey(),
            'form_handle' => 'tenant-a-form',
            'submission_id' => 'sub-a-1',
            'status' => 'success',
            'payload' => [],
            'error_message' => null,
        ]);
    });

    // Switch to tenantB and assert tenantA's row is NOT visible.
    $this->tenantB->execute(function (): void {
        $count = ActivityLogEntry::query()->where('form_handle', 'tenant-a-form')->count();
        expect($count)->toBe(0); // Tenant B's DB has no such row — DB-level isolation
    });

    // Switch back to tenantA, row IS visible.
    $this->tenantA->execute(function (): void {
        $count = ActivityLogEntry::query()->where('form_handle', 'tenant-a-form')->count();
        expect($count)->toBe(1);
    });
});
