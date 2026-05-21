<?php

use Statamic\Facades\Form;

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

    // Keys MUST be flat — not nested under a `mailerlite:` wrapper.
    expect($yaml)->not->toContain("\nmailerlite:");
    expect($yaml)->toContain('enabled: true');
    expect($yaml)->toContain('mappings:');
});
