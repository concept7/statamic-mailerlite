<?php

use Concept7\StatamicMailerLite\Fieldtypes\FormFields;
use Illuminate\Routing\Route;
use Statamic\Contracts\Forms\Form as FormContract;
use Statamic\Facades\Blueprint;

it('preloads the form blueprint fields as options', function () {
    $blueprint = Blueprint::makeFromFields([
        'email' => ['type' => 'text'],
        'name' => ['type' => 'text'],
    ])->setHandle('contact')->setNamespace('forms');

    $form = Mockery::mock(FormContract::class);
    $form->shouldReceive('blueprint')->andReturn($blueprint);

    $route = new Route(['GET'], 'cp/forms/{form}/edit', []);
    $route->parameters = ['form' => $form];

    request()->setRouteResolver(fn (): Route => $route);

    $options = (new FormFields)->preload()['options'];

    expect(collect($options)->pluck('value')->all())->toBe([
        'email',
        'name',
    ]);
    expect(collect($options)->pluck('label')->all())->toBe([
        'Email',
        'Name',
    ]);
});

it('preloads an empty option list when the route has no form', function () {
    expect((new FormFields)->preload()['options'])->toBe([]);
});

it('preloads an empty option list when a form handle cannot be resolved', function () {
    $route = new Route(['GET'], 'cp/forms/{form}/edit', []);
    $route->parameters = ['form' => 'missing'];

    request()->setRouteResolver(fn (): Route => $route);

    expect((new FormFields)->preload()['options'])->toBe([]);
});
