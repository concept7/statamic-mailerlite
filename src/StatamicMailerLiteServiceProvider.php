<?php

namespace Concept7\StatamicMailerLite;

use Concept7\StatamicMailerLite\Listeners\SubmissionCreatedListener;
use Statamic\Contracts\Forms\Form as FormContract;
use Statamic\Events\SubmissionCreated;
use Statamic\Facades\Form;
use Statamic\Fields\Field;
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
        // bootAddon() already runs inside Statamic's booted phase, so the form
        // repository is available and config fields can be appended directly.
        // Wrapping this in Statamic::booted() would queue a callback that never
        // runs — runBootedCallbacks() is already mid-drain at this point.
        Form::all()->each(fn (FormContract $form) => Form::appendConfigFields(
            $form->handle(),
            'MailerLite',
            static::configFields($form),
        ));
    }

    /**
     * Build the MailerLite section appended to a form's native configure page.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function configFields(FormContract $form): array
    {
        $formFieldOptions = $form->blueprint()->fields()->all()
            ->mapWithKeys(fn (Field $field): array => [$field->handle() => $field->display()])
            ->all();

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
            ],
            'mailerlite_field_mapping' => [
                'type' => 'grid',
                'mode' => 'table',
                'display' => __('Field mapping'),
                'instructions' => __('Map each form field to a MailerLite subscriber field.'),
                'add_row' => __('Add mapping'),
                'fields' => [
                    [
                        'handle' => 'form_field',
                        'field' => [
                            'type' => 'select',
                            'display' => __('Form field'),
                            'options' => $formFieldOptions,
                            'clearable' => false,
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
