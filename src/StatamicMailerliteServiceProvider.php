<?php

namespace Concept7\StatamicMailerLite;

use Concept7\StatamicMailerLite\Listeners\SubmissionCreatedListener;
use Concept7\StatamicMailerLite\Stache\FormConfigStore;
use Statamic\Events\SubmissionCreated;
use Statamic\Facades\CP\Nav;
use Statamic\Providers\AddonServiceProvider;

class StatamicMailerLiteServiceProvider extends AddonServiceProvider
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
            Nav::create('MailerLite')
                ->section('Tools')
                ->route('statamic-mailerlite.form-config.index')
                ->icon('mail');
        });
    }
}
