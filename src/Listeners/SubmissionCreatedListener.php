<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Listeners;

use Concept7\StatamicMailerLite\Jobs\CreateSubscriberJob;
use Statamic\Events\SubmissionCreated;
use Statamic\Facades\Addon;

class SubmissionCreatedListener
{
    public function handle(SubmissionCreated $event): void
    {
        $form = $event->submission->form();

        $enabled = $form->get('enabled');
        $mappings = $form->get('mappings');
        $groups = $form->get('groups');

        if ($enabled !== true) {
            return;
        }

        if (! is_array($mappings) || $mappings === []) {
            return;
        }

        $apiKey = Addon::get('concept7/statamic-mailerlite')->setting('api_key');

        if (! is_string($apiKey) || blank($apiKey)) {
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
