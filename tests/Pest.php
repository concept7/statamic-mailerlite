<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Activity\ActivityLogEntry;
use Concept7\StatamicMailerLite\Activity\ActivityLogStore;
use Concept7\StatamicMailerLite\Tests\TestCase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

uses(TestCase::class)->in(
    'Activity',
    'CP',
    'Console',
    'Fieldtypes',
    'Forms',
    'Listeners',
    'MailerLite',
    'Settings',
    'Storage',
    'Sync',
);

// Activity log is file-backed (Phase 6 D-04) — clear the JSONL file between tests
// so suites don't observe each other's writes.
uses()->beforeEach(function (): void {
    ActivityLogStore::clear();
})->in('Activity', 'CP', 'Console', 'Sync');

uses()->afterEach(function (): void {
    ActivityLogStore::clear();
    ActivityLogStore::$pathOverride = null;
})->in('Activity', 'CP', 'Console', 'Sync');

if (! function_exists('seedActivityLogEntry')) {
    /**
     * Write an activity-log entry directly to the JSONL store with a controlled
     * id + created_at. Replaces the Eloquent-era pattern of
     * `$row = ActivityLogEntry::create([...]); $row->created_at = X; $row->save();`
     * which is no longer expressible — entries are immutable readonly objects
     * (Phase 6 D-04).
     *
     * @param  array{
     *     form_handle?: string,
     *     submission_id?: string|null,
     *     status?: string,
     *     payload?: array<string, mixed>,
     *     error_message?: string|null,
     * }  $attrs
     */
    function seedActivityLogEntry(array $attrs = [], ?Carbon $createdAt = null): ActivityLogEntry
    {
        $entry = new ActivityLogEntry(
            id: (string) Str::uuid(),
            form_handle: (string) ($attrs['form_handle'] ?? 'contact'),
            submission_id: array_key_exists('submission_id', $attrs)
                ? (is_string($attrs['submission_id']) ? $attrs['submission_id'] : null)
                : null,
            status: (string) ($attrs['status'] ?? 'success'),
            payload: isset($attrs['payload']) && is_array($attrs['payload']) ? $attrs['payload'] : [],
            error_message: array_key_exists('error_message', $attrs)
                ? (is_string($attrs['error_message']) ? $attrs['error_message'] : null)
                : null,
            created_at: $createdAt ?? Carbon::now(),
        );
        ActivityLogStore::append($entry);

        return $entry;
    }
}
