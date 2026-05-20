<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Storage;

use Spatie\Multitenancy\Multitenancy;

final class TenancyDetector
{
    /**
     * Resolves the active storage mode from the host environment.
     *
     * See documentation.md § Phase 5 D-02 + D-13 (Spatie v4 wired-up + DB-mode discrimination)
     * and § Threats T-DETECTOR-FALSE-POSITIVE-IN-TESTS.
     */
    public static function resolveStorageMode(): StorageMode
    {
        // Level 1: Spatie wired up?
        if (! app()->bound(Multitenancy::class)) {
            return StorageMode::Yaml;
        }

        // Level 2: tenant DB connection configured? Non-null → DB mode.
        if (config('multitenancy.tenant_database_connection_name') !== null) {
            return StorageMode::SpatieDatabase;
        }

        return StorageMode::SpatieFile;
    }
}
