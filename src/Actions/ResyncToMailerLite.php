<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Actions;

use Concept7\StatamicMailerLite\Sync\SyncSubscriberJob;
use Statamic\Actions\Action;
use Statamic\Contracts\Forms\Submission;

/**
 * Submission Action: dispatch a fresh SyncSubscriberJob for the selected submissions.
 *
 * Auto-discovered by Statamic's AddonServiceProvider via src/Actions/. Shows up on
 * the form's built-in Submissions list when the form has MailerLite sync enabled.
 */
class ResyncToMailerLite extends Action
{
    protected $icon = 'refresh';

    public function visibleTo($item): bool
    {
        if (! $item instanceof Submission) {
            return false;
        }

        // @phpstan-ignore-next-line — Form.get() is provided by ContainsData trait on the concrete.
        return $item->form()->get('enabled') === true;
    }

    public function authorize($user, $item): bool
    {
        return true;
    }

    public function buttonText(): string
    {
        /** @translation */
        return 'Re-sync to MailerLite|Re-sync :count submissions to MailerLite';
    }

    public function confirmationText(): string
    {
        /** @translation */
        return 'Re-sync this submission to MailerLite?|Re-sync these :count submissions to MailerLite?';
    }

    public function run($items, $values): void
    {
        foreach ($items as $submission) {
            if (! $submission instanceof Submission) {
                continue;
            }

            // Pass the submission data inline so the job doesn't need the on-disk
            // copy — works for both store:true and store:false. The submission
            // exists in this context (we only got it because Statamic listed it),
            // so $submission->data() is always populated.
            SyncSubscriberJob::dispatch(
                (string) $submission->id(),
                $submission->form()->handle(),
                $submission->data()->all(),
            );
        }
    }
}
