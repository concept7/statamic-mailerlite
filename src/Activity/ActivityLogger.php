<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Activity;

final class ActivityLogger
{
    public function __construct(
        private readonly PayloadRedactor $redactor,
    ) {}

    /**
     * Append a single activity-log row. Append-only; payload redacted before persistence.
     *
     * Writes a JSON Lines entry to storage/app/concept7/mailerlite/activity-log.jsonl
     * via ActivityLogStore. Filesystem failures (disk full, permissions) propagate so
     * the job's finally block surfaces them; the job-side wrap in SyncSubscriberJob
     * protects the form submitter from logger failures.
     *
     * See documentation.md § Phase 2 D-16..D-19 + § Phase 6 D-04 (DB → JSONL).
     *
     * @param  array<string, mixed>  $payload  Pre-redaction.
     */
    public function log(
        string $formHandle,
        ?string $submissionId,
        string $status,
        array $payload,
        ?string $errorMessage,
    ): void {
        ActivityLogEntry::create([
            'form_handle' => $formHandle,
            'submission_id' => $submissionId,
            'status' => $status,
            'payload' => $this->redactor->redact($payload),
            'error_message' => $errorMessage,
        ]);
    }
}
