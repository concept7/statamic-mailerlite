<?php

namespace Concept7\StatamicMailerLite;

use Concept7\StatamicMailerLite\Listeners\SubmissionCreatedListener;
use Statamic\Events\SubmissionCreated;
use Statamic\Facades\Form;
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
    }
}
