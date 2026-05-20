<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Console\Commands;

use Concept7\StatamicMailerLite\Activity\ActivityLogEntry;
use Illuminate\Console\Command;

/**
 * Auto-prune activity log rows older than --days days (default 90).
 *
 * Scheduled daily by the service provider. Auto-discovered from src/Console/Commands/.
 * See documentation.md § Phase 4 D-12.
 */
final class PruneActivityLogCommand extends Command
{
    protected $signature = 'mailerlite:prune-activity-log {--days=90 : Prune entries older than this many days}';

    protected $description = 'Prune MailerLite activity log entries older than the configured retention period.';

    public function handle(): int
    {
        $daysRaw = $this->option('days');
        $days = is_numeric($daysRaw) ? max(0, (int) $daysRaw) : 90;
        $cutoff = now()->subDays($days);

        $deleted = ActivityLogEntry::query()
            ->where('created_at', '<', $cutoff)
            ->delete();

        $this->info("Pruned {$deleted} activity log entries older than {$days} days.");

        return self::SUCCESS;
    }
}
