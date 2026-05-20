<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Activity;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Statamic\Facades\Form;

/**
 * Append a single attempt to the submission's `mailerlite_sync.attempts[]` list.
 *
 * Storage source-of-truth is the Statamic Submission YAML — see documentation.md
 * § Phase 6 D-05 (submissions-as-source-of-truth). Was Eloquent (D-16),
 * then JSONL (D-04, SUPERSEDED).
 *
 * D-17 single-call-site invariant preserved: SyncSubscriberJob::handle()'s finally
 * block is the sole caller; one log() call per outcome (success/permanent/transient).
 */
final class ActivityLogger
{
    public function __construct(
        private readonly PayloadRedactor $redactor,
    ) {}

    /**
     * Append a single attempt. Payload redacted before persistence (D-18).
     *
     * Gracefully no-ops with a Laravel-log warning when the submission cannot be
     * located — e.g. form.store:false (no on-disk submission), submission deleted,
     * or unknown form handle. Form submitters never see logger failures.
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
        if ($submissionId === null || $submissionId === '') {
            Log::warning('MailerLite activity log skipped — missing submission id', [
                'form_handle' => $formHandle,
                'status' => $status,
            ]);

            return;
        }

        $form = Form::find($formHandle);
        if ($form === null) {
            Log::warning('MailerLite activity log skipped — unknown form', [
                'form_handle' => $formHandle,
                'submission_id' => $submissionId,
                'status' => $status,
            ]);

            return;
        }

        $submission = $form->submission($submissionId);
        if ($submission === null) {
            // form.store:false, deleted submission, or retry path with synthetic id.
            // No on-disk YAML to annotate — log to Laravel and move on.
            Log::warning('MailerLite activity log skipped — submission not on disk', [
                'form_handle' => $formHandle,
                'submission_id' => $submissionId,
                'status' => $status,
            ]);

            return;
        }

        $sync = $submission->get('mailerlite_sync');
        $existingAttempts = (is_array($sync) && isset($sync['attempts']) && is_array($sync['attempts']))
            ? $sync['attempts']
            : [];

        $existingAttempts[] = [
            'id' => (string) Str::uuid(),
            'attempted_at' => Carbon::now()->toIso8601String(),
            'status' => $status,
            'payload' => $this->redactor->redact($payload),
            'error_message' => $errorMessage,
        ];

        $submission->set('mailerlite_sync', ['attempts' => $existingAttempts]);
        // save() — the addon's own listener subscribes to SubmissionCreated (only fires
        // on $isNew), not SubmissionSaved, so this re-save does not re-dispatch a sync.
        $submission->save();
    }
}
