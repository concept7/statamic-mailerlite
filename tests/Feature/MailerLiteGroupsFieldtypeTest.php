<?php

use Concept7\StatamicMailerLite\Fieldtypes\MailerLiteGroups;
use Statamic\Facades\Addon;

it('returns no groups when no api key is configured', function () {
    $addon = Mockery::mock();
    $addon->shouldReceive('setting')->with('api_key')->andReturn(null);

    Addon::shouldReceive('get')->with('concept7/statamic-mailerlite')->andReturn($addon);

    expect((new MailerLiteGroups)->getIndexItems(request()))->toBeEmpty();
});
