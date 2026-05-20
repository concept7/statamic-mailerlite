<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Tests\MultitenantTestCase;
use Concept7\StatamicMailerLite\Tests\TestCase;

// Pest 4 limitation: `uses(X)->in('Dir')` plus `uses(Y)->in('Dir/SpecificFile.php')`
// raises TestCaseAlreadyInUse — directory catch-all + per-file override is rejected
// in either declaration order. Resolution: enumerate Phase 1-4 TestCase files
// explicitly for directories that ALSO contain Phase 5 MultitenantTestCase files,
// and bind Phase 5 files separately. Directories without Phase 5 files keep the
// catch-all `->in('Dir')` form.
uses(TestCase::class)->in(
    'Compat',
    'Console',
    'Fieldtypes',
    'Forms',
    'Listeners',
    'MailerLite',
    'Settings',
    'Storage',
);

// Phase 1-4 files in directories that also host Phase 5 tenant-aware tests.
// Listed explicitly to avoid the directory-level catch-all conflict.
uses(TestCase::class)->in(
    'Activity/ActivityLogEntryMigrationTest.php',
    'Activity/ActivityLogEntryModeAConnectionTest.php',
    'Activity/ActivityLoggerTest.php',
    'Activity/PayloadRedactorTest.php',
    'CP/ActivityControllerTest.php',
    'CP/DashboardControllerTest.php',
    'CP/NavTest.php',
    'CP/PermissionTest.php',
    'CP/RateLimiterRegistrationTest.php',
    'CP/RetryControllerTest.php',
    'CP/RouteRegistrationTest.php',
    'Sync/SyncPipelineIntegrationTest.php',
    'Sync/SyncSubscriberJobTest.php',
);

// Phase 5 — tenant-aware tests use MultitenantTestCase. Listed explicitly so
// the file-level binding wins inside Activity/, CP/, Sync/, Provider/ (which
// have no directory-level catch-all that would conflict).
uses(MultitenantTestCase::class)->in(
    'Provider/StorageBindingResolutionTest.php',
    'Sync/SyncSubscriberJobTenantContextTest.php',
    'Activity/ActivityLogEntryTenantConnectionTest.php',
    'CP/EnsureCurrentTenantGuardTest.php',
    'MultitenantTestCaseSmokeTest.php',
);
