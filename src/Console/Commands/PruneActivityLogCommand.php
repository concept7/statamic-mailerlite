<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Console\Commands;

use Concept7\StatamicMailerLite\Activity\ActivityLogEntry;
use Concept7\StatamicMailerLite\Activity\ActivityLogStore;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Auto-prune activity log rows older than --days days (default 90).
 *
 * Scheduled daily by the service provider. Auto-discovered from src/Console/Commands/.
 *
 * Implementation: full rewrite of the JSONL file keeping only rows with
 * created_at >= cutoff. O(n) read + write — fine at v1.0 marketplace scale.
 *
 * See documentation.md § Phase 4 D-12 + § Phase 6 D-04 (DB → JSONL).
 */
final class PruneActivityLogCommand extends Command
{
    protected $signature = 'mailerlite:prune-activity-log {--days=90 : Prune entries older than this many days}';

    protected $description = 'Prune MailerLite activity log entries older than the configured retention period.';

    public function handle(): int
    {
        $daysRaw = $this->option('days');
        $days = is_numeric($daysRaw) ? max(0, (int) $daysRaw) : 90;
        $cutoff = Carbon::now()->subDays($days);

        $deleted = ActivityLogStore::rewrite(
            static fn (ActivityLogEntry $entry): bool => $entry->created_at->greaterThanOrEqualTo($cutoff),
        );

        $this->info("Pruned {$deleted} activity log entries older than {$days} days.");

        return self::SUCCESS;
    }
}
