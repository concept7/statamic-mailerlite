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
 * In-memory reduce over the JSONL store now that the activity log is file-backed
 * (Phase 6 D-04). Was SQL aggregation under Eloquent — kept the same projection
 * shape so the Vue dashboard need not change.
 *
 * See documentation.md § Phase 4 D-01..D-04 + § Phase 6 D-04.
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

        return ActivityLogEntry::all()
            ->groupBy('form_handle')
            ->mapWithKeys(function (Collection $rowsForForm, string|int $handle) use ($since): array {
                $projection = new stdClass;
                $projection->form_handle = (string) $handle;

                /** @var ActivityLogEntry|null $latest */
                $latest = $rowsForForm->sortByDesc(fn (ActivityLogEntry $row): int => $row->created_at->getTimestamp())->first();
                // BL-01: normalize to ISO-8601 UTC so the front-end's Date() parses an
                // unambiguous instant. See § Phase 4 BL-01.
                $projection->last_sync = $latest === null
                    ? null
                    : $latest->created_at->copy()->utc()->toIso8601String();

                $projection->failure_count_24h = $rowsForForm
                    ->filter(static fn (ActivityLogEntry $row): bool => in_array(
                        $row->status,
                        ['permanent_failure', 'transient_failure'],
                        true,
                    ))
                    ->filter(static fn (ActivityLogEntry $row): bool => $row->created_at->greaterThanOrEqualTo($since))
                    ->count();

                return [(string) $handle => $projection];
            });
    }
}
