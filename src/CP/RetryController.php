<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\CP;

use Concept7\StatamicMailerLite\Activity\ActivityLogEntry;
use Concept7\StatamicMailerLite\Storage\StorageDriverInterface;
use Concept7\StatamicMailerLite\Sync\SyncSubscriberJob;
use Illuminate\Http\JsonResponse;
use Statamic\Contracts\Forms\Form as FormContract;
use Statamic\Http\Controllers\CP\CpController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Retry endpoint for failure activity-log rows. One-click, idempotent (upsert), no confirm dialog.
 *
 * Route-level `can:configure mailerlite` + `throttle:mailerlite-retry` middleware.
 * Returns JSON (not redirect) — XHR re-issues 302 as POST causing infinite redirect loops.
 */
class RetryController extends CpController
{
    /**
     * Statamic binds {form} to a FormContract via Form::find() and 404s on null before
     * the controller runs. URL segment is `{log}` (not `{entry}`) — `entry` is bound to
     * Statamic Entry model and would 404 on activity-log UUIDs.
     */
    public function store(FormContract $form, string $log): JsonResponse
    {
        $formHandle = $form->handle();

        // Scoped find: an attempt UUID from another form cannot resolve here.
        $row = ActivityLogEntry::find($log, $formHandle);

        if ($row === null) {
            throw new NotFoundHttpException("Activity log entry not found: {$log}");
        }

        // Honour `enabled` flag as kill-switch — never retry when the operator has
        // toggled the integration off, even for historical failure rows.
        $driver = app(StorageDriverInterface::class);
        $config = $driver->getFormConfig($formHandle);
        if (($config['enabled'] ?? false) !== true) {
            return response()->json([
                'success' => false,
                'message' => __('MailerLite sync is disabled for this form.'),
            ], 422);
        }

        // Pass the stored post-mapped payload as submissionData — the job detects
        // the shape and bypasses mapFields() so we do not double-map on retry.
        // Strict empty-string check (not ??) — an empty-string id must fall through.
        $originalSubmissionId = $row->submission_id;
        $submissionId = $originalSubmissionId !== null && $originalSubmissionId !== ''
            ? $originalSubmissionId
            : 'retry-'.$row->id;

        SyncSubscriberJob::dispatch(
            submissionId: $submissionId,
            formHandle: $row->form_handle,
            submissionData: $row->payload,
        );

        return response()->json([
            'success' => true,
            'message' => __('Retry dispatched.'),
        ]);
    }
}
