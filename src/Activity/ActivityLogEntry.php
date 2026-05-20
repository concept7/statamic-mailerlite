<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Activity;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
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
}
