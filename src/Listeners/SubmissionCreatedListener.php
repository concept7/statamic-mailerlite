<?php

namespace Concept7\StatamicMailerLite\Listeners;

use Concept7\StatamicMailerLite\Jobs\CreateSubscriberJob;
use Concept7\StatamicMailerLite\Stache\FormConfigRepository;
use Statamic\Events\SubmissionCreated;
use Statamic\Facades\Addon;

class SubmissionCreatedListener
{
    public function __construct(
        private FormConfigRepository $repository,
    ) {}

    public function handle(SubmissionCreated $event): void
    {
        $formHandle = $event->submission->form()->handle();
        $config = $this->repository->findByForm($formHandle);

        if (! $config || ! $config->enabled()) {
            return;
        }

        $apiKey = Addon::get('concept7/statamic-mailerlite')->setting('api_key');

        if (! $apiKey) {
            return;
        }

        CreateSubscriberJob::dispatch(
            submissionData: $event->submission->data()->all(),
            fieldMapping: $config->fieldMapping(),
            subscriberGroups: $config->subscriberGroups(),
            apiKey: $apiKey,
        );
    }
}
