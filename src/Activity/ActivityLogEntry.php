<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Activity;

use Concept7\StatamicMailerLite\Storage\StorageMode;
use Concept7\StatamicMailerLite\Storage\TenancyDetector;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property ?string $tenant_id
 * @property string $form_handle
 * @property ?string $submission_id
 * @property string $status
 * @property array<string, mixed> $payload
 * @property ?string $error_message
 * @property ?Carbon $created_at
 */
final class ActivityLogEntry extends Model
{
    use HasUuids;

    protected $table = 'mailerlite_activity_log';

    /** Append-only log — UPDATED_AT disabled; migration omits the column. See § Phase 2 D-17. */
    public const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'form_handle',
        'submission_id',
        'status',
        'payload',
        'error_message',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Mode-aware connection routing — per-tenant DB connection in SpatieDatabase mode,
     * default connection on Mode A and SpatieFile.
     *
     * See documentation.md § Phase 5 D-05 + § Threats T-ACTIVITY-LOG-DOUBLE-MIGRATION.
     */
    public function getConnectionName(): ?string
    {
        if (TenancyDetector::resolveStorageMode() === StorageMode::SpatieDatabase) {
            // Defense-in-depth: fall back to default connection if config is non-string.
            $tenantConnection = config('multitenancy.tenant_database_connection_name');

            return is_string($tenantConnection) ? $tenantConnection : config('database.default');
        }

        return config('database.default');
    }
}
