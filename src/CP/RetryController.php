<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\CP;

use Concept7\StatamicMailerLite\Activity\ActivityLogEntry;
use Concept7\StatamicMailerLite\CP\Concerns\EnsuresCurrentTenant;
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
 *
 * See documentation.md § Phase 4 D-08 + D-11 + CP-05 + § Threats T-04-IDOR + T-04-RETRY-STAMPEDE.
 */
class RetryController extends CpController
{
    use EnsuresCurrentTenant;

    /**
     * Statamic binds {form} to a FormContract via Form::find() and 404s on null before
     * the controller runs. URL segment is `{log}` (not `{entry}`) — `entry` is bound to
     * Statamic Entry model and would 404 on activity-log UUIDs.
     */
    public function store(FormContract $form, string $log): JsonResponse
    {
        $this->ensureCurrentTenant();

        $row = ActivityLogEntry::query()->find($log);

        if ($row === null) {
            throw new NotFoundHttpException("Activity log entry not found: {$log}");
        }

        $formHandle = $form->handle();

        if ($row->form_handle !== $formHandle) {
            // Mitigates T-04-IDOR — see documentation.md § Threats.
            throw new NotFoundHttpException(
                "Activity log entry does not belong to form: {$formHandle}"
            );
        }

        // Honour `enabled` flag as kill-switch — see documentation.md § Phase 4 WR-04.
        $driver = app(StorageDriverInterface::class);
        $config = $driver->getFormConfig($formHandle);
        if (($config['enabled'] ?? false) !== true) {
            return response()->json([
                'success' => false,
                'message' => __('MailerLite sync is disabled for this form.'),
            ], 422);
        }

        // Pass stored post-mapped payload as submissionData — job detects the shape and
        // bypasses mapFields() (Phase 4 CP-05). WR-07: strict empty-string check, not ??.
        $originalSubmissionId = $row->submission_id;
        $submissionId = is_string($originalSubmissionId) && $originalSubmissionId !== ''
            ? $originalSubmissionId
            : 'retry-'.$row->id;

        SyncSubscriberJob::dispatch(
            submissionId: $submissionId,
            formHandle: $row->form_handle,
            submissionData: is_array($row->payload) ? $row->payload : [],
            tenantId: $row->tenant_id,
        );

        return response()->json([
            'success' => true,
            'message' => __('Retry dispatched.'),
        ]);
    }
}
