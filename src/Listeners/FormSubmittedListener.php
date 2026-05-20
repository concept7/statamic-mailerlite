<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Listeners;

use Statamic\Events\FormSubmitted;

final class FormSubmittedListener
{
    /**
     * Capture the visitor's IP onto the submission BEFORE it persists.
     *
     * FormSubmitted fires pre-persist; Submission::data() returns a Collection so use set().
     * Do NOT persist here — FormController persists next and a double-persist would fire
     * SubmissionCreated twice.
     *
     * See documentation.md § Phase 2 D-03 + SYNC-01.
     */
    public function handle(FormSubmitted $event): void
    {
        $event->submission->set('ip_address', request()->ip());
    }
}
