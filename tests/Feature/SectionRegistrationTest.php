<?php

use Concept7\StatamicMailerLite\StatamicMailerLiteServiceProvider;
use Statamic\Facades\Form;

it('appends the MailerLite section to forms during bootAddon', function () {
    $form = Form::make('contact');

    Form::partialMock()->shouldReceive('all')->andReturn(collect([$form]));

    app()->getProvider(StatamicMailerLiteServiceProvider::class)->bootAddon();

    $sections = Form::extraConfigFor('contact');

    expect($sections)->toHaveKey('mailer_lite');
    expect(array_keys($sections['mailer_lite']['fields']))
        ->toBe(['mailerlite_enabled', 'mailerlite_group', 'mailerlite_field_mapping']);
});
