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

    protected $vite = [
        'input' => ['resources/js/addon.js'],
        'publicDirectory' => 'resources/dist',
    ];

    public function bootAddon(): void
    {
        // Registered with the '*' wildcard so booting never enumerates forms —
        // with statamic/eloquent-driver that would query the database, which
        // may be unreachable or unmigrated while the app still has to boot
        // (package:discover, Larastan analysis, first deploy).
        Form::appendConfigFields(
            '*',
            'MailerLite',
            static::configFields(),
        );
    }

    /**
     * Build the MailerLite section appended to every form's native configure page.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function configFields(): array
    {
        return [
            'mailerlite_enabled' => [
                'type' => 'toggle',
                'display' => __('Enable MailerLite sync'),
                'instructions' => __('When on, submissions to this form are synced to MailerLite as subscribers.'),
                'default' => false,
            ],
            'mailerlite_group' => [
                'type' => 'mailer_lite_groups',
                'display' => __('Group'),
                'instructions' => __('Subscribers will be added to this MailerLite group.'),
                'mode' => 'select',
                'max_items' => 1,
                'show_when' => [
                    'mailerlite_enabled' => true,
                ],
            ],
            'mailerlite_field_mapping' => [
                'type' => 'grid',
                'mode' => 'table',
                'display' => __('Field mapping'),
                'instructions' => __('Map each form field to a MailerLite subscriber field.'),
                'add_row' => __('Add mapping'),
                'show_when' => [
                    'mailerlite_enabled' => true,
                ],
                'fields' => [
                    [
                        'handle' => 'form_field',
                        'field' => [
                            'type' => 'form_fields',
                            'display' => __('Form field'),
                        ],
                    ],
                    [
                        'handle' => 'mailerlite_field',
                        'field' => [
                            'type' => 'mailer_lite_fields',
                            'display' => __('MailerLite field'),
                            'mode' => 'select',
                            'max_items' => 1,
                        ],
                    ],
                ],
            ],
        ];
    }
}
