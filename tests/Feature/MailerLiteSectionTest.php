<?php

use Statamic\Facades\Form;

/**
 * ROADMAP success criterion 1 — the MailerLite section is appended to every
 * Statamic form's configure page with the three locked fields (enabled,
 * mappings, groups). Statamic 6 exposes the appended config via
 * Form::extraConfigFor($handle), which keys each registered section by
 * Str::snake of the display title — so "MailerLite" becomes "mailer_lite".
 */
it('appends the MailerLite section to every form configure page', function () {
    Form::make('any_form')->title('Any Form')->save();

    $extras = Form::extraConfigFor('any_form');

    expect($extras)->toHaveKey('mailer_lite');
    expect($extras['mailer_lite']['display'])->toBe('MailerLite');
});

it('registers enabled, mappings, and groups fields on the appended section', function () {
    Form::make('any_form')->title('Any Form')->save();

    $fields = Form::extraConfigFor('any_form')['mailer_lite']['fields'];

    expect($fields)->toHaveKeys(['enabled', 'mappings', 'groups']);
    expect($fields['enabled']['type'])->toBe('toggle');
    expect($fields['enabled']['default'])->toBeFalse();
    expect($fields['mappings']['type'])->toBe('replicator');
    expect($fields['groups']['type'])->toBe('mailerlite_group');
});

it('configures the mapping replicator with form_field + mailerlite_field sub-fields', function () {
    Form::make('any_form')->title('Any Form')->save();

    $mappingFields = Form::extraConfigFor('any_form')['mailer_lite']['fields']['mappings']['sets']['main']['sets']['mapping']['fields'];

    expect($mappingFields)->toHaveCount(2);
    expect($mappingFields[0])->toMatchArray([
        'handle' => 'form_field',
        'field' => [
            'type' => 'text',
            'display' => 'Form field',
        ],
    ]);
    expect($mappingFields[1])->toMatchArray([
        'handle' => 'mailerlite_field',
        'field' => [
            'type' => 'mailerlite_field',
            'display' => 'MailerLite field',
            'max_items' => 1,
        ],
    ]);
});
