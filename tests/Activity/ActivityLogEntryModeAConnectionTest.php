<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Activity\ActivityLogEntry;
use Concept7\StatamicMailerLite\Storage\StorageMode;
use Concept7\StatamicMailerLite\Storage\TenancyDetector;

// File runs under TestCase (Mode A) via the explicit per-file binding in
// tests/Pest.php. Split out from ActivityLogEntryTenantConnectionTest.php
// because Pest 4's per-test `->uses(TestCase::class)` does NOT actually
// bypass a file-level MultitenantTestCase binding — getPackageProviders()
// from MultitenantTestCase still runs and registers Spatie, defeating the
// "no Spatie boot" intent of the Mode A regression test.

it('routes ActivityLogEntry queries to the default connection in Yaml mode (Mode A) — TEN-04', function (): void {
    // app()->bound(Multitenancy::class) is false on AddonTestCase — detector
    // returns Yaml. Override returns config('database.default') for both
    // Yaml and SpatieFile modes; only SpatieDatabase reroutes to the tenant
    // connection.
    expect(TenancyDetector::resolveStorageMode())->toBe(StorageMode::Yaml);

    $entry = new ActivityLogEntry;
    expect($entry->getConnectionName())->toBe(config('database.default'));

    // The query connection should resolve to 'testing' (the in-memory sqlite
    // landlord set up by AddonTestCase::getEnvironmentSetUp).
    expect(ActivityLogEntry::query()->getConnection()->getName())->toBe('testing');
});
