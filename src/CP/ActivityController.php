<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\CP;

use Concept7\StatamicMailerLite\Activity\ActivityLogEntry;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Statamic\Contracts\Forms\Form as FormContract;
use Statamic\Http\Controllers\CP\CpController;

/**
 * Per-form activity log Inertia view (rows newest first). Retry endpoint lives in RetryController.
 */
class ActivityController extends CpController
{
    /**
     * Statamic binds {form} to a FormContract via Form::find() and 404s on null before
     * the controller runs — the parameter type must match the binding.
     */
    public function show(FormContract $form): InertiaResponse
    {
        $handle = $form->handle();

        // Cap at 500 rows to bound the Inertia payload.
        $entries = ActivityLogEntry::forForm($handle)
            ->sortByDesc(fn (ActivityLogEntry $entry): int => $entry->created_at->getTimestamp())
            ->take(500)
            ->map(fn (ActivityLogEntry $entry): array => [
                'id' => $entry->id,
                'created_at' => $entry->created_at->toIso8601String(),
                'status' => $entry->status,
                'payload' => $entry->payload,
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
