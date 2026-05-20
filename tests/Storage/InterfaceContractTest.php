<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Storage\StorageDriverInterface;

it('exposes the five required storage methods with locked signatures', function () {
    $reflection = new ReflectionClass(StorageDriverInterface::class);

    expect($reflection->isInterface())->toBeTrue();

    $methods = collect($reflection->getMethods())->keyBy->getName();

    expect($methods)->toHaveKeys([
        'getApiKey',
        'saveApiKey',
        'getFormConfig',
        'saveFormConfig',
        'allFormConfigs',
    ]);

    // Locked return types per D-12 + D-13.
    expect((string) $methods['getApiKey']->getReturnType())->toBe('string');
    expect((string) $methods['saveApiKey']->getReturnType())->toBe('void');
    expect((string) $methods['getFormConfig']->getReturnType())->toBe('array');
    expect((string) $methods['saveFormConfig']->getReturnType())->toBe('void');
    expect((string) $methods['allFormConfigs']->getReturnType())->toBe('array');

    // Locked parameter shapes (count + name + type) — additional STOR-06 hardening.
    expect($methods['saveApiKey']->getParameters())->toHaveCount(1);
    expect($methods['saveApiKey']->getParameters()[0]->getName())->toBe('key');
    expect((string) $methods['saveApiKey']->getParameters()[0]->getType())->toBe('string');

    expect($methods['getFormConfig']->getParameters())->toHaveCount(1);
    expect($methods['getFormConfig']->getParameters()[0]->getName())->toBe('handle');
    expect((string) $methods['getFormConfig']->getParameters()[0]->getType())->toBe('string');

    expect($methods['saveFormConfig']->getParameters())->toHaveCount(2);
    expect($methods['saveFormConfig']->getParameters()[0]->getName())->toBe('handle');
    expect($methods['saveFormConfig']->getParameters()[1]->getName())->toBe('data');
});

arch('storage namespace does not leak debugging functions')
    ->expect('Concept7\StatamicMailerLite\Storage')
    ->not->toUse(['dd', 'dump', 'ray', 'var_dump']);
