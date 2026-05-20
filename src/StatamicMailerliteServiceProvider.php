<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite;

use Concept7\StatamicMailerLite\MailerLite\Contracts\MailerLiteServiceInterface;
use Concept7\StatamicMailerLite\MailerLite\MailerLiteService;
use Statamic\Facades\Form;
use Statamic\Providers\AddonServiceProvider;
use Statamic\Statamic;

class StatamicMailerLiteServiceProvider extends AddonServiceProvider
{
    /**
     * Container bindings. AddonSettings is singleton — pure facade reader, no
     * per-request state. MailerLiteService is bound through its interface so
     * the Job can type-hint the interface and tests can mock it.
     */
    public function register(): void
    {
        parent::register();

        $this->app->singleton(AddonSettings::class);
        $this->app->singleton(MailerLiteServiceInterface::class, MailerLiteService::class);
    }

    /**
     * Listeners and the Submission Action are auto-discovered from src/Listeners
     * and src/Actions by the parent AddonServiceProvider. The only thing boot()
     * does explicitly is append the per-form MailerLite config section.
     */
    public function boot(): void
    {
        parent::boot();

        Statamic::booted(fn (): null => $this->registerFormSection());
    }

    /**
     * Register the per-form MailerLite section (enabled toggle + mappings replicator + groups).
     * Persists to the form's own YAML — no addon-side mirror.
     */
    private function registerFormSection(): null
    {
        Form::appendConfigFields('*', 'MailerLite', [
            'enabled' => [
                'type' => 'toggle',
                'display' => __('MailerLite sync'),
                'instructions' => __('When enabled, submissions to this form sync to MailerLite as subscribers.'),
                'default' => false,
            ],
            'mappings' => [
                'type' => 'replicator',
                'display' => __('Field mapping'),
                'instructions' => __('Add a row to map a form field to a MailerLite subscriber field.'),
                'sets' => [
                    'main' => [
                        'sets' => [
                            'mapping' => [
                                'display' => __('Mapping'),
                                'fields' => [
                                    [
                                        'handle' => 'form_field',
                                        'field' => [
                                            'type' => 'text',
                                            'display' => __('Form field'),
                                        ],
                                    ],
                                    [
                                        'handle' => 'mailerlite_field',
                                        'field' => [
                                            'type' => 'mailerlite_field',
                                            'display' => __('MailerLite field'),
                                            // max_items:1 makes Relationship::process() return a scalar
                                            // string (not an array) — required by the job's typed shape.
                                            'max_items' => 1,
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'groups' => [
                'type' => 'mailerlite_group',
                'display' => __('Groups'),
                'instructions' => __('Subscribers will be added to every group selected here.'),
            ],
        ]);

        return null;
    }
}
