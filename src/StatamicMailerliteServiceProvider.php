<?php

namespace Concept7\StatamicMailerlite;

use Concept7\StatamicMailerlite\Listeners\SubmissionCreatedListener;
use Concept7\StatamicMailerlite\Stache\FormConfigStore;
use Statamic\Events\SubmissionCreated;
use Statamic\Facades\CP\Nav;
use Statamic\Providers\AddonServiceProvider;

class StatamicMailerliteServiceProvider extends AddonServiceProvider
{
    protected $listen = [
        SubmissionCreated::class => [
            SubmissionCreatedListener::class,
        ],
    ];

    protected $vite = [
        'input' => ['resources/js/addon.js'],
        'publicDirectory' => 'resources/dist',
    ];

    public function register(): void
    {
        parent::register();

        $this->app->booted(function () {
            $this->app['stache']->registerStore(
                (new FormConfigStore)->directory(base_path('content/mailerlite'))
            );
        });
    }

    public function bootAddon(): void
    {
        Nav::extend(function () {
            Nav::tools('MailerLite')
                ->route('statamic-mailerlite.form-config.index')
                ->icon('mail');
        });
    }
}
