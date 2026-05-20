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
     * Does NOT catch DB exceptions — propagate so failed-jobs table catches them. The
     * job-side wrap in SyncSubscriberJob protects the form submitter from DB failures.
     *
     * See documentation.md § Phase 2 D-16..D-19.
     *
     * @param  array<string, mixed>  $payload  Pre-redaction.
     */
    public function log(
        ?string $tenantId,
        string $formHandle,
        ?string $submissionId,
        string $status,
        array $payload,
        ?string $errorMessage,
    ): void {
        ActivityLogEntry::create([
            'tenant_id' => $tenantId,
            'form_handle' => $formHandle,
            'submission_id' => $submissionId,
            'status' => $status,
            'payload' => $this->redactor->redact($payload),
            'error_message' => $errorMessage,
        ]);
    }
}
