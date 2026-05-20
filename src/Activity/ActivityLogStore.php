<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Activity;

use Illuminate\Support\Collection;

/**
 * File-backed activity log store (JSON Lines, append-only).
 *
 * Each entry is one JSON object on its own line at
 * `storage/app/concept7/mailerlite/activity-log.jsonl`. Append writes use
 * `LOCK_EX` to keep concurrent jobs from interleaving partial lines.
 *
 * Originally an Eloquent table — see documentation.md § Phase 6 D-04 for the
 * v1.0 marketplace migration drop.
 */
final class ActivityLogStore
{
    /**
     * Allow tests / hosts to override the storage path without monkey-patching
     * `storage_path()`. Null = use the default.
     */
    public static ?string $pathOverride = null;

    public static function path(): string
    {
        return self::$pathOverride ?? storage_path('app/concept7/mailerlite/activity-log.jsonl');
    }

    public static function append(ActivityLogEntry $entry): void
    {
        $path = self::path();
        $dir = dirname($path);
        if (! is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        file_put_contents(
            $path,
            json_encode($entry->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).PHP_EOL,
            FILE_APPEND | LOCK_EX,
        );
    }

    /**
     * @return Collection<int, ActivityLogEntry>
     */
    public static function all(): Collection
    {
        $path = self::path();
        if (! is_file($path)) {
            return new Collection;
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return new Collection;
        }

        return collect($lines)
            ->map(static fn (string $line): ?ActivityLogEntry => self::parseLine($line))
            ->filter()
            ->values();
    }

    /**
     * Rewrite the file keeping only entries matching the predicate. Returns
     * the count of removed entries.
     *
     * @param  callable(ActivityLogEntry): bool  $shouldKeep
     */
    public static function rewrite(callable $shouldKeep): int
    {
        $path = self::path();
        if (! is_file($path)) {
            return 0;
        }
        $all = self::all();
        $kept = $all->filter($shouldKeep)->values();
        $removed = $all->count() - $kept->count();
        if ($removed === 0) {
            return 0;
        }
        $contents = $kept
            ->map(static fn (ActivityLogEntry $entry): string => json_encode(
                $entry->toArray(),
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ))
            ->implode(PHP_EOL);
        file_put_contents(
            $path,
            $contents === '' ? '' : $contents.PHP_EOL,
            LOCK_EX,
        );

        return $removed;
    }

    public static function clear(): void
    {
        $path = self::path();
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private static function parseLine(string $line): ?ActivityLogEntry
    {
        $data = json_decode($line, associative: true);
        if (! is_array($data)) {
            return null;
        }

        return ActivityLogEntry::fromArray($data);
    }
}
