<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Fieldtypes\MailerLiteFieldFieldtype;
use Concept7\StatamicMailerLite\MailerLite\Contracts\MailerLiteServiceInterface;
use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteHttpException;
use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteValidationException;
use Concept7\StatamicMailerLite\Storage\StorageDriverInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Statamic\Fieldtypes\Relationship;

afterEach(function (): void {
    Mockery::close();
    // Clear the static per-request cache between tests via reflection.
    $r = new ReflectionClass(MailerLiteFieldFieldtype::class);
    if ($r->hasProperty('cache')) {
        $p = $r->getProperty('cache');
        $p->setAccessible(true);
        $p->setValue(null, []);
    }
});

function makeMailerLiteFieldFieldtype(): MailerLiteFieldFieldtype
{
    // Statamic Fieldtypes have a complex constructor surface — instantiating
    // bare may not exercise the parent's wiring. For unit testing the override
    // methods, a bare new is sufficient because we don't call the inherited
    // dropdown-render path.
    return new MailerLiteFieldFieldtype;
}

it('declares static handle = mailerlite_field (D-18 auto-discovery key)', function (): void {
    $reflection = new ReflectionClass(MailerLiteFieldFieldtype::class);
    $handle = $reflection->getStaticPropertyValue('handle');
    expect($handle)->toBe('mailerlite_field');
});

it('extends Statamic\\Fieldtypes\\Relationship (D-13)', function (): void {
    expect(is_subclass_of(MailerLiteFieldFieldtype::class, Relationship::class))->toBeTrue();
});

it('is a final class', function (): void {
    $reflection = new ReflectionClass(MailerLiteFieldFieldtype::class);
    expect($reflection->isFinal())->toBeTrue();
});

it('getIndexItems returns email baseline + live-fetched items mapped from listFields (FT-01 + FT-05)', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('valid-key-1234567890123456789012345678');
    app()->instance(StorageDriverInterface::class, $driver);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('listFields')->with('valid-key-1234567890123456789012345678')->andReturn([
        ['id' => 'first_name', 'title' => 'First Name'],
        ['id' => 'company', 'title' => 'Company'],
    ]);
    app()->instance(MailerLiteServiceInterface::class, $service);

    $items = makeMailerLiteFieldFieldtype()->getIndexItems(null);

    expect($items)->toBeInstanceOf(Collection::class);
    $values = $items->values()->all();
    expect($values[0])->toBe(['id' => 'email', 'title' => 'Email (built-in)']);
    expect($values[1])->toBe(['id' => 'first_name', 'title' => 'First Name']);
    expect($values[2])->toBe(['id' => 'company', 'title' => 'Company']);
});

it('getIndexItems returns email-only when API key is empty (no log warning) (D-17 + FT-04)', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('');
    app()->instance(StorageDriverInterface::class, $driver);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldNotReceive('listFields');
    app()->instance(MailerLiteServiceInterface::class, $service);

    Log::spy();

    $items = makeMailerLiteFieldFieldtype()->getIndexItems(null);
    $values = $items->values()->all();

    expect($values)->toBe([['id' => 'email', 'title' => 'Email (built-in)']]);
    Log::shouldNotHaveReceived('warning');
});

it('getIndexItems returns email-only + warning on MailerLiteValidationException (D-17 + FT-04)', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('invalid-key-1234567890123456789012345678');
    app()->instance(StorageDriverInterface::class, $driver);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('listFields')->andThrow(new MailerLiteValidationException('bad key', 422));
    app()->instance(MailerLiteServiceInterface::class, $service);

    Log::spy();

    $items = makeMailerLiteFieldFieldtype()->getIndexItems(null);
    expect($items->values()->all())->toBe([['id' => 'email', 'title' => 'Email (built-in)']]);

    Log::shouldHaveReceived('warning')
        ->with('MailerLite fieldtype fetch failed', Mockery::on(function ($context): bool {
            return ($context['fieldtype'] ?? '') === MailerLiteFieldFieldtype::class
                && isset($context['message']);
        }))
        ->once();
});

it('getIndexItems returns email-only + warning on MailerLiteHttpException (D-17 + FT-04)', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('any-key-1234567890123456789012345678');
    app()->instance(StorageDriverInterface::class, $driver);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('listFields')->andThrow(new MailerLiteHttpException('Service Unavailable', 503));
    app()->instance(MailerLiteServiceInterface::class, $service);

    Log::spy();

    $items = makeMailerLiteFieldFieldtype()->getIndexItems(null);
    expect($items->values()->all())->toBe([['id' => 'email', 'title' => 'Email (built-in)']]);

    Log::shouldHaveReceived('warning')->once();
});

it("toItemArray('email') returns the synthetic baseline (FT-05 + D-16)", function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('');
    app()->instance(StorageDriverInterface::class, $driver);

    $reflection = new ReflectionClass(MailerLiteFieldFieldtype::class);
    $method = $reflection->getMethod('toItemArray');
    $method->setAccessible(true);

    $result = $method->invoke(makeMailerLiteFieldFieldtype(), 'email');
    expect($result)->toBe(['id' => 'email', 'title' => 'Email (built-in)']);
});

it('toItemArray for an unknown id returns ["id" => $id, "title" => $id] fallback', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('');
    app()->instance(StorageDriverInterface::class, $driver);

    $reflection = new ReflectionClass(MailerLiteFieldFieldtype::class);
    $method = $reflection->getMethod('toItemArray');
    $method->setAccessible(true);

    $result = $method->invoke(makeMailerLiteFieldFieldtype(), 'orphan_handle');
    expect($result)->toBe(['id' => 'orphan_handle', 'title' => 'orphan_handle']);
});

it('per-request cache uses sha256 of api key as key (T-FT-CACHE-CROSS-TENANT)', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('cached-key-1234567890123456789012345678');
    app()->instance(StorageDriverInterface::class, $driver);

    $callCount = 0;
    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('listFields')->andReturnUsing(function () use (&$callCount) {
        $callCount++;

        return [['id' => 'a', 'title' => 'A']];
    });
    app()->instance(MailerLiteServiceInterface::class, $service);

    // Two calls, same api key -> SDK hit ONCE.
    makeMailerLiteFieldFieldtype()->getIndexItems(null);
    makeMailerLiteFieldFieldtype()->getIndexItems(null);

    expect($callCount)->toBe(1);
});

it('per-request cache distinguishes by api key (cache miss when key changes within same request — Phase 5 forward-compat)', function (): void {
    $apiKey = 'first-key-1234567890123456789012345678';
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturnUsing(function () use (&$apiKey) {
        return $apiKey;
    });
    app()->instance(StorageDriverInterface::class, $driver);

    $callCount = 0;
    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('listFields')->andReturnUsing(function () use (&$callCount) {
        $callCount++;

        return [['id' => 'a', 'title' => 'A']];
    });
    app()->instance(MailerLiteServiceInterface::class, $service);

    makeMailerLiteFieldFieldtype()->getIndexItems(null);
    $apiKey = 'second-key-1234567890123456789012345678';
    makeMailerLiteFieldFieldtype()->getIndexItems(null);

    expect($callCount)->toBe(2); // Different keys -> two SDK calls
});
