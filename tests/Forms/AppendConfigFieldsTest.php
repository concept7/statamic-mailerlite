<?php

declare(strict_types=1);

use Statamic\Facades\Form;

/**
 * Verifies the MailerLite section is registered against ALL forms and
 * carries the locked three-field structure (D-06 + UI-SPEC).
 */
it('registers a section against all form handles via appendConfigFields *', function (): void {
    // FormRepository::extraConfigFor($handle) returns the configs whose
    // 'handles' arg matches $handle or '*' (vendor FormRepository.php:101-104).
    $sections = Form::extraConfigFor('any-form-handle');

    $hasSection = collect($sections)->contains(function ($section): bool {
        return ($section['display'] ?? null) === 'MailerLite';
    });

    expect($hasSection)->toBeTrue();
});

it('section has three top-level fields: enabled, mappings, groups (D-06)', function (): void {
    $sections = Form::extraConfigFor('contact');
    $section = collect($sections)->first(fn ($s) => ($s['display'] ?? null) === 'MailerLite');

    $fieldHandles = array_keys($section['fields']);

    expect($fieldHandles)->toBe(['enabled', 'mappings', 'groups']);
});

it('enabled field is a toggle with the locked label and default false (D-06 + UI-SPEC)', function (): void {
    $sections = Form::extraConfigFor('contact');
    $section = collect($sections)->first(fn ($s) => ($s['display'] ?? null) === 'MailerLite');
    $enabled = $section['fields']['enabled'];

    expect($enabled['type'])->toBe('toggle');
    expect($enabled['display'])->toBe('MailerLite sync');
    expect($enabled['default'])->toBeFalse();
    expect($enabled['instructions'])
        ->toBe('When enabled, submissions to this form sync to MailerLite as subscribers.');
});

it('mappings field is a replicator with one set named "mapping" containing form_field + mailerlite_field children', function (): void {
    $sections = Form::extraConfigFor('contact');
    $section = collect($sections)->first(fn ($s) => ($s['display'] ?? null) === 'MailerLite');
    $mappings = $section['fields']['mappings'];

    expect($mappings['type'])->toBe('replicator');
    expect($mappings['display'])->toBe('Field mapping');
    expect($mappings['instructions'])->toBe('Add a row to map a form field to a MailerLite subscriber field.');

    $mappingSet = $mappings['sets']['main']['sets']['mapping'] ?? null;
    expect($mappingSet)->not->toBeNull();

    $childHandles = array_map(fn ($f) => $f['handle'], $mappingSet['fields']);
    expect($childHandles)->toBe(['form_field', 'mailerlite_field']);
});

it('mappings.mailerlite_field child uses the custom mailerlite_field fieldtype (D-06)', function (): void {
    $sections = Form::extraConfigFor('contact');
    $section = collect($sections)->first(fn ($s) => ($s['display'] ?? null) === 'MailerLite');
    $mlField = $section['fields']['mappings']['sets']['main']['sets']['mapping']['fields'][1];

    expect($mlField['handle'])->toBe('mailerlite_field');
    expect($mlField['field']['type'])->toBe('mailerlite_field');
});

it('groups field uses the custom mailerlite_group fieldtype (D-06 + FT-02)', function (): void {
    $sections = Form::extraConfigFor('contact');
    $section = collect($sections)->first(fn ($s) => ($s['display'] ?? null) === 'MailerLite');
    $groups = $section['fields']['groups'];

    expect($groups['type'])->toBe('mailerlite_group');
    expect($groups['display'])->toBe('Groups');
    expect($groups['instructions'])->toBe('Subscribers will be added to every group selected here.');
});

it('section uses none of the reserved Statamic form-config handles (title, honeypot, store, email)', function (): void {
    // RESEARCH Anti-Patterns line 452: reserved keys are silently dropped
    // (FormRepository.php:99). Defensive test ensuring our handles dodge them.
    $sections = Form::extraConfigFor('any');
    $section = collect($sections)->first(fn ($s) => ($s['display'] ?? null) === 'MailerLite');
    $reserved = ['title', 'honeypot', 'store', 'email'];

    foreach (array_keys($section['fields']) as $handle) {
        expect($reserved)->not->toContain($handle);
    }
});
