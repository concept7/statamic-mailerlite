<?php

use Concept7\StatamicMailerLite\Fieldtypes\MailerLiteFields;
use Statamic\Facades\Addon;

it('returns only the built-in email baseline when no api key is configured', function () {
    $addon = Mockery::mock();
    $addon->shouldReceive('setting')->with('api_key')->andReturn(null);

    Addon::shouldReceive('get')->with('concept7/statamic-mailerlite')->andReturn($addon);

    $items = (new MailerLiteFields)->getIndexItems(request());

    expect($items)->toHaveCount(1);
    expect($items->first())->toMatchArray(['id' => 'email']);
});
