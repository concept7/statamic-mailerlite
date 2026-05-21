<?php

namespace Concept7\StatamicMailerLite;

use Concept7\StatamicMailerLite\Listeners\SubmissionCreatedListener;
use Statamic\Events\SubmissionCreated;
use Statamic\Providers\AddonServiceProvider;

class StatamicMailerLiteServiceProvider extends AddonServiceProvider
{
    protected $listen = [
        SubmissionCreated::class => [
            SubmissionCreatedListener::class,
        ],
    ];

    public function register(): void
    {
        parent::register();
    }

    public function bootAddon(): void
    {
        //
    }
}
