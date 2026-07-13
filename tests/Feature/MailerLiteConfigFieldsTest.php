<?php

use Concept7\StatamicMailerLite\StatamicMailerLiteServiceProvider;

it('builds the MailerLite section with the three config fields', function () {
    $fields = StatamicMailerLiteServiceProvider::configFields();

    expect($fields)->toHaveKeys(['mailerlite_enabled', 'mailerlite_group', 'mailerlite_field_mapping']);
    expect($fields['mailerlite_enabled']['type'])->toBe('toggle');
    expect($fields['mailerlite_enabled']['default'])->toBeFalse();
    expect($fields['mailerlite_group']['type'])->toBe('mailer_lite_groups');
    expect($fields['mailerlite_group'])->not->toHaveKey('max_items');
    expect($fields['mailerlite_field_mapping']['type'])->toBe('grid');
});

it('uses a single-select MailerLite field inside the mapping grid', function () {
    $fields = StatamicMailerLiteServiceProvider::configFields();

    $mailerLiteField = collect($fields['mailerlite_field_mapping']['fields'])
        ->firstWhere('handle', 'mailerlite_field')['field'];

    expect($mailerLiteField['type'])->toBe('mailer_lite_fields');
    expect($mailerLiteField['max_items'])->toBe(1);
});

it('uses the dynamic form fields fieldtype inside the mapping grid', function () {
    $fields = StatamicMailerLiteServiceProvider::configFields();

    $formField = collect($fields['mailerlite_field_mapping']['fields'])
        ->firstWhere('handle', 'form_field')['field'];

    expect($formField['type'])->toBe('form_fields');
});

it('only shows the group and field mapping when sync is enabled', function () {
    $fields = StatamicMailerLiteServiceProvider::configFields();

    expect($fields['mailerlite_enabled'])->not->toHaveKey('show_when');
    expect($fields['mailerlite_group']['show_when'])->toBe(['mailerlite_enabled' => true]);
    expect($fields['mailerlite_field_mapping']['show_when'])->toBe(['mailerlite_enabled' => true]);
});
