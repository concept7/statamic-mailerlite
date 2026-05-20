<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\CP;

use Concept7\StatamicMailerLite\Activity\ActivityLogEntry;
use Concept7\StatamicMailerLite\CP\Concerns\EnsuresCurrentTenant;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Statamic\Contracts\Forms\Form as FormContract;
use Statamic\Http\Controllers\CP\CpController;

/**
 * Per-form activity log Inertia view (rows newest first). Retry endpoint lives in RetryController.
 *
 * See documentation.md § Phase 4 CP-04 + CP-06.
 */
class ActivityController extends CpController
{
    use EnsuresCurrentTenant;

    /**
     * Statamic binds {form} to a FormContract via Form::find() and 404s on null before
     * the controller runs — the parameter type must match the binding.
     */
    public function show(FormContract $form): InertiaResponse
    {
        $this->ensureCurrentTenant();

        $handle = $form->handle();

        // WR-05: cap at 500 rows to bound the Inertia payload — see documentation.md § Phase 4 WR-05.
        $entries = ActivityLogEntry::query()
            ->where('form_handle', $handle)
            ->orderBy('created_at', 'desc')
            ->limit(500)
            ->get()
            ->map(fn (ActivityLogEntry $entry): array => [
                'id' => $entry->id,
                'created_at' => $entry->created_at?->toIso8601String(),
                'status' => $entry->status,
                'payload' => $entry->payload ?? [],
                'error_message' => $entry->error_message,
                'can_retry' => in_array($entry->status, ['transient_failure', 'permanent_failure'], true),
                // Route segment is `{log}` not `{entry}` — `entry` is bound to Statamic Entry model.
                'retry_url' => cp_route('mailerlite.activity.retry', ['form' => $handle, 'log' => $entry->id]),
            ])
            ->values()
            ->all();

        return Inertia::render('MailerLiteActivity', [
            'form' => [
                'handle' => $handle,
                'title' => $form->title(),
            ],
            'entries' => $entries,
            'dashboardUrl' => cp_route('mailerlite.dashboard'),
        ]);
    }
}
