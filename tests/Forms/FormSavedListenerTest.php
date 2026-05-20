<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Listeners\FormSavedListener;
use Concept7\StatamicMailerLite\Storage\StorageDriverInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Event;
use Statamic\Contracts\Forms\Form;
use Statamic\Events\FormSaved;

afterEach(function (): void {
    Mockery::close();
});

function makeFormMockWithMailerLiteConfig(string $handle, array $config): Form
{
    $form = Mockery::mock(Form::class);
    $form->shouldReceive('handle')->andReturn($handle);
    $form->shouldReceive('get')->with('enabled')
        ->andReturn($config['enabled'] ?? null);
    $form->shouldReceive('get')->with('mappings')
        ->andReturn($config['mappings'] ?? null);
    $form->shouldReceive('get')->with('groups')
        ->andReturn($config['groups'] ?? null);

    return $form;
}

it('calls saveFormConfig EXACTLY ONCE when MailerLite is enabled (D-21)', function (): void {
    $form = makeFormMockWithMailerLiteConfig('contact', [
        'enabled' => true,
        'mappings' => [
            ['form_field' => 'name', 'mailerlite_field' => 'subscriber_name'],
        ],
        'groups' => ['1001'],
    ]);

    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('saveFormConfig')
        ->with('contact', Mockery::on(function ($data): bool {
            return $data['enabled'] === true
                && isset($data['fields'])
                && isset($data['groups'])
                && $data['fields'][0]['form_field'] === 'name';
        }))
        ->times(1);

    (new FormSavedListener($driver))->handle(new FormSaved($form));
});

it('does NOT call saveFormConfig when enabled is false (FORM-05)', function (): void {
    $form = makeFormMockWithMailerLiteConfig('disabled-form', [
        'enabled' => false,
        'mappings' => [],
        'groups' => [],
    ]);

    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldNotReceive('saveFormConfig');

    (new FormSavedListener($driver))->handle(new FormSaved($form));
});

it('does NOT call saveFormConfig when MailerLite section is absent / null values (FORM-05)', function (): void {
    $form = makeFormMockWithMailerLiteConfig('untouched-form', [
        // All keys null — Statamic returns null for get() on a key not in form data
    ]);

    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldNotReceive('saveFormConfig');

    (new FormSavedListener($driver))->handle(new FormSaved($form));
});

it('does NOT call saveFormConfig when enabled is truthy-but-not-true (D-19 strict comparison)', function (): void {
    $form = makeFormMockWithMailerLiteConfig('weird-form', [
        'enabled' => 1, // truthy int, not strict bool true
        'mappings' => [],
        'groups' => [],
    ]);

    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldNotReceive('saveFormConfig');

    (new FormSavedListener($driver))->handle(new FormSaved($form));
});

it('rekeys mappings -> fields when calling saveFormConfig (Phase 1 D-02 storage contract)', function (): void {
    $form = makeFormMockWithMailerLiteConfig('mapping-form', [
        'enabled' => true,
        'mappings' => [
            ['form_field' => 'email', 'mailerlite_field' => 'email'],
            ['form_field' => 'first_name', 'mailerlite_field' => 'name'],
        ],
        'groups' => ['1001', '1002'],
    ]);

    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('saveFormConfig')
        ->with('mapping-form', Mockery::on(function ($data): bool {
            // The Phase 1 storage shape uses `fields` (plural), not `mappings`.
            return array_key_exists('fields', $data)
                && ! array_key_exists('mappings', $data)
                && count($data['fields']) === 2
                && $data['fields'][1]['form_field'] === 'first_name';
        }))
        ->once();

    (new FormSavedListener($driver))->handle(new FormSaved($form));
});

it('passes groups through unchanged (FORM-04)', function (): void {
    $form = makeFormMockWithMailerLiteConfig('groups-form', [
        'enabled' => true,
        'mappings' => [],
        'groups' => ['100', '200', '300'],
    ]);

    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('saveFormConfig')
        ->with('groups-form', Mockery::on(function ($data): bool {
            return $data['groups'] === ['100', '200', '300'];
        }))
        ->once();

    (new FormSavedListener($driver))->handle(new FormSaved($form));
});

it('is final and does NOT implement ShouldQueue (synchronous run inside CP request)', function (): void {
    $reflection = new ReflectionClass(FormSavedListener::class);

    expect($reflection->isFinal())->toBeTrue();
    expect($reflection->implementsInterface(ShouldQueue::class))->toBeFalse();
});

it('takes exactly one constructor parameter — private readonly StorageDriverInterface (D-22)', function (): void {
    $reflection = new ReflectionClass(FormSavedListener::class);
    $params = $reflection->getConstructor()->getParameters();

    expect($params)->toHaveCount(1);
    expect($params[0]->getName())->toBe('driver');
    expect((string) $params[0]->getType())->toBe(StorageDriverInterface::class);

    $property = $reflection->getProperty('driver');
    expect($property->isReadOnly())->toBeTrue();
    expect($property->isPrivate())->toBeTrue();
});

it('handle() takes a single FormSaved parameter and returns void', function (): void {
    $method = new ReflectionMethod(FormSavedListener::class, 'handle');
    $params = $method->getParameters();
    expect($params)->toHaveCount(1);
    expect((string) $params[0]->getType())->toBe(FormSaved::class);
    expect((string) $method->getReturnType())->toBe('void');
});

it('Statamic auto-discovers FormSavedListener — Event::hasListeners(FormSaved) is true after boot', function (): void {
    // Phase 2 P05 deviation precedent: src/Listeners/* are auto-discovered by
    // Statamic\Providers\AddonServiceProvider::bootEvents() (vendor:279).
    // No explicit Event::listen call needed in our provider.
    expect(Event::hasListeners(FormSaved::class))->toBeTrue();
});
