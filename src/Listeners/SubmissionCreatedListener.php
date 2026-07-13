<?php

namespace Concept7\StatamicMailerLite\Listeners;

use Concept7\StatamicMailerLite\Jobs\CreateSubscriberJob;
use Statamic\Events\SubmissionCreated;
use Statamic\Facades\Addon;
use Statamic\Support\Arr;

class SubmissionCreatedListener
{
    public function handle(SubmissionCreated $event): void
    {
        $form = $event->submission->form();

        if ($form->get('mailerlite_enabled') !== true) {
            return;
        }

        $fieldMapping = $form->get('mailerlite_field_mapping') ?: [];

        if (! is_array($fieldMapping) || $fieldMapping === []) {
            return;
        }

        $apiKey = Addon::get('concept7/statamic-mailerlite')->setting('api_key');

        if (blank($apiKey)) {
            return;
        }

        $group = $form->get('mailerlite_group');

        dispatch(new CreateSubscriberJob(
            submissionData: $event->submission->data()->all(),
            fieldMapping: array_values($fieldMapping),
            subscriberGroups: filled($group) ? Arr::wrap($group) : [],
            apiKey: $apiKey,
            ipAddress: request()->ip(),
        ));
    }
}
