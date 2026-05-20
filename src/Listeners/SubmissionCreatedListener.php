<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Listeners;

use Concept7\StatamicMailerLite\Sync\SyncSubscriberJob;
use Statamic\Events\SubmissionCreated;

final class SubmissionCreatedListener
{
    /**
     * Thin dispatch gate — early-returns when the form has MailerLite sync disabled,
     * then dispatches the job. Reads `enabled` directly off the form's own YAML
     * (populated via Form::appendConfigFields). No addon-side config repository.
     */
    public function handle(SubmissionCreated $event): void
    {
        $form = $event->submission->form();

        if ($form->get('enabled') !== true) {
            return;
        }

        // Pass in-memory data when the form does not store — the queued job can't
        // load it from disk.
        $submissionData = $form->store() ? null : $event->submission->data()->all();

        SyncSubscriberJob::dispatch(
            (string) $event->submission->id(),
            $form->handle(),
            $submissionData,
        );
    }
}
