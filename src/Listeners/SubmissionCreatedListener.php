<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Listeners;

use Concept7\StatamicMailerLite\Jobs\CreateSubscriberJob;
use Concept7\StatamicMailerLite\Support\AddonSettings;
use Statamic\Events\SubmissionCreated;

class SubmissionCreatedListener
{
    public function handle(SubmissionCreated $event): void
    {
        $form = $event->submission->form();

        if ($form === null) {
            return;
        }

        $enabled = $form->get('enabled');
        $mappings = $form->get('mappings');
        $groups = $form->get('groups');

        if ($enabled !== true) {
            return;
        }

        if (! is_array($mappings) || $mappings === []) {
            return;
        }

        $apiKey = AddonSettings::apiKey();

        if ($apiKey === null) {
            return;
        }

        dispatch(new CreateSubscriberJob(
            submissionData: $event->submission->data()->all(),
            fieldMapping: array_values($mappings),
            subscriberGroups: is_array($groups) ? array_values($groups) : [],
            apiKey: $apiKey,
        ));
    }
}
