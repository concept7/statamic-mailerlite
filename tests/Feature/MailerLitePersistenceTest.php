<?php

use Statamic\Facades\Form;

/**
 * ROADMAP success criterion 2 — saving a form persists the three MailerLite
 * keys (enabled / mappings / groups) flat at the top level of the form's own
 * YAML, not nested under a `mailerlite:` key.
 */
it('persists enabled / mappings / groups flat at the top level of the form record', function () {
    $form = Form::make('persist_test')->title('Persist Test');
    $form->set('enabled', true);
    $form->set('mappings', [
        ['form_field' => 'email', 'mailerlite_field' => 'email', 'type' => 'mapping'],
    ]);
    $form->set('groups', ['group-uuid-1']);
    $form->save();

    $reloaded = Form::find('persist_test');

    expect($reloaded)->not->toBeNull();
    expect($reloaded->get('enabled'))->toBeTrue();
    expect($reloaded->get('mappings'))->toBeArray()->toHaveCount(1);
    expect($reloaded->get('mappings')[0])->toMatchArray([
        'form_field' => 'email',
        'mailerlite_field' => 'email',
    ]);
    expect($reloaded->get('groups'))->toBe(['group-uuid-1']);
});

it('writes the three keys flat (no top-level "mailerlite:" wrapper in the YAML)', function () {
    $form = Form::make('flat_yaml_test')->title('Flat YAML Test');
    $form->set('enabled', true);
    $form->set('mappings', [
        ['form_field' => 'email', 'mailerlite_field' => 'email'],
    ]);
    $form->save();

    $yaml = file_get_contents($form->path());

    // The locked persistence model writes the keys flat — they MUST NOT live
    // under a `mailerlite:` namespace. The reference implementation HANDOFF.md
    // suggested this nesting; the CONTEXT.md correction is what this assertion
    // pins down.
    expect($yaml)->not->toContain("\nmailerlite:");
    expect($yaml)->toContain('enabled: true');
    expect($yaml)->toContain('mappings:');
});
