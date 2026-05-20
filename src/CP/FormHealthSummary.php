<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\CP;

use Concept7\StatamicMailerLite\Activity\ActivityLogEntry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use stdClass;

/**
 * Read-model for the dashboard's per-form health aggregate.
 *
 * See documentation.md § Phase 4 D-01..D-04 (sort, failure window, rolling 24h).
 */
final class FormHealthSummary
{
    /**
     * Aggregate stats keyed by form_handle: {form_handle, last_sync, failure_count_24h}.
     *
     * @return Collection<string, stdClass>
     */
    public function allByFormHandle(): Collection
    {
        $since = Carbon::now()->subHours(24);

        /** @var Collection<int, ActivityLogEntry> $rows */
        $rows = ActivityLogEntry::query()
            ->selectRaw('form_handle')
            ->selectRaw('MAX(created_at) as last_sync')
            ->selectRaw(
                'SUM(CASE WHEN status IN (?, ?) AND created_at >= ? THEN 1 ELSE 0 END) as failure_count_24h',
                ['permanent_failure', 'transient_failure', $since],
            )
            ->groupBy('form_handle')
            ->get();

        // Project each Eloquent row into the documented stdClass shape.
        return $rows
            ->mapWithKeys(function (ActivityLogEntry $row): array {
                $projection = new stdClass;
                $projection->form_handle = (string) $row->getAttribute('form_handle');
                $lastSync = $row->getAttribute('last_sync');
                // BL-01: normalize MAX(created_at) (which bypasses $casts) to ISO-8601 UTC
                // so the front-end's Date() parses an unambiguous instant. See § Phase 4 BL-01.
                $projection->last_sync = $lastSync === null
                    ? null
                    : Carbon::parse((string) $lastSync, 'UTC')->toIso8601String();
                $projection->failure_count_24h = (int) $row->getAttribute('failure_count_24h');

                return [$projection->form_handle => $projection];
            });
    }
}
