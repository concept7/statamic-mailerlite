<?php

use Concept7\StatamicMailerLite\StatamicMailerLiteServiceProvider;
use Statamic\Contracts\Forms\Form as FormContract;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Form;

it('builds the MailerLite section with the three config fields', function () {
    $fields = StatamicMailerLiteServiceProvider::configFields(Form::make('contact'));

    expect($fields)->toHaveKeys(['mailerlite_enabled', 'mailerlite_group', 'mailerlite_field_mapping']);
    expect($fields['mailerlite_enabled']['type'])->toBe('toggle');
    expect($fields['mailerlite_enabled']['default'])->toBeFalse();
    expect($fields['mailerlite_group']['type'])->toBe('mailer_lite_groups');
    expect($fields['mailerlite_group']['max_items'])->toBe(1);
    expect($fields['mailerlite_field_mapping']['type'])->toBe('grid');
});

it('uses a single-select MailerLite field inside the mapping grid', function () {
    $fields = StatamicMailerLiteServiceProvider::configFields(Form::make('contact'));

    $mailerLiteField = collect($fields['mailerlite_field_mapping']['fields'])
        ->firstWhere('handle', 'mailerlite_field')['field'];

    expect($mailerLiteField['type'])->toBe('mailer_lite_fields');
    expect($mailerLiteField['max_items'])->toBe(1);
});

it('offers the form fields as form_field options', function () {
    $blueprint = Blueprint::makeFromFields([
        'email' => ['type' => 'text'],
        'name' => ['type' => 'text'],
    ])->setHandle('contact')->setNamespace('forms');

    $form = Mockery::mock(FormContract::class);
    $form->shouldReceive('handle')->andReturn('contact');
    $form->shouldReceive('blueprint')->andReturn($blueprint);

    $options = collect(StatamicMailerLiteServiceProvider::configFields($form)['mailerlite_field_mapping']['fields'])
        ->firstWhere('handle', 'form_field')['field']['options'];

    expect($options)->toHaveKeys(['email', 'name']);
});
