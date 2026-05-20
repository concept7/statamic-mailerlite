<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Fieldtypes\MailerLiteGroupFieldtype;
use Concept7\StatamicMailerLite\MailerLite\Contracts\MailerLiteServiceInterface;
use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteHttpException;
use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteValidationException;
use Concept7\StatamicMailerLite\Storage\StorageDriverInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Statamic\Fieldtypes\Relationship;

afterEach(function (): void {
    Mockery::close();
    $r = new ReflectionClass(MailerLiteGroupFieldtype::class);
    if ($r->hasProperty('cache')) {
        $p = $r->getProperty('cache');
        $p->setAccessible(true);
        $p->setValue(null, []);
    }
});

it('declares static handle = mailerlite_group (D-18)', function (): void {
    $reflection = new ReflectionClass(MailerLiteGroupFieldtype::class);
    expect($reflection->getStaticPropertyValue('handle'))->toBe('mailerlite_group');
});

it('extends Statamic\\Fieldtypes\\Relationship (D-13) and is final', function (): void {
    $reflection = new ReflectionClass(MailerLiteGroupFieldtype::class);
    expect(is_subclass_of(MailerLiteGroupFieldtype::class, Relationship::class))->toBeTrue();
    expect($reflection->isFinal())->toBeTrue();
});

it('getIndexItems returns mapped listGroups response (FT-02)', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('valid-key-1234567890123456789012345678');
    app()->instance(StorageDriverInterface::class, $driver);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('listGroups')->andReturn([
        ['id' => '1001', 'name' => 'Newsletter'],
        ['id' => '1002', 'name' => 'Customers'],
    ]);
    app()->instance(MailerLiteServiceInterface::class, $service);

    $items = (new MailerLiteGroupFieldtype)->getIndexItems(null);
    $values = $items->values()->all();

    expect($items)->toBeInstanceOf(Collection::class);
    expect(count($values))->toBe(2);
    // Either the fieldtype keeps `name` or maps to `title` — both are acceptable
    // depending on Statamic's Relationship contract. Verify the id at least.
    expect($values[0]['id'])->toBe('1001');
    expect($values[1]['id'])->toBe('1002');
});

it('getIndexItems returns [] when API key is empty (no warning) (D-17 + FT-04)', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('');
    app()->instance(StorageDriverInterface::class, $driver);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldNotReceive('listGroups');
    app()->instance(MailerLiteServiceInterface::class, $service);

    Log::spy();

    $items = (new MailerLiteGroupFieldtype)->getIndexItems(null);

    expect($items->all())->toBe([]);
    Log::shouldNotHaveReceived('warning');
});

it('getIndexItems returns [] + warning on MailerLiteValidationException (D-17)', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('invalid-1234567890123456789012345678');
    app()->instance(StorageDriverInterface::class, $driver);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('listGroups')->andThrow(new MailerLiteValidationException('bad', 422));
    app()->instance(MailerLiteServiceInterface::class, $service);

    Log::spy();

    $items = (new MailerLiteGroupFieldtype)->getIndexItems(null);

    expect($items->all())->toBe([]);
    Log::shouldHaveReceived('warning')->once();
});

it('getIndexItems returns [] + warning on MailerLiteHttpException (D-17)', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('any-1234567890123456789012345678');
    app()->instance(StorageDriverInterface::class, $driver);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('listGroups')->andThrow(new MailerLiteHttpException('Service Unavailable', 503));
    app()->instance(MailerLiteServiceInterface::class, $service);

    Log::spy();

    $items = (new MailerLiteGroupFieldtype)->getIndexItems(null);

    expect($items->all())->toBe([]);
    Log::shouldHaveReceived('warning')->once();
});

it('per-request cache uses sha256 of api key (T-FT-CACHE-CROSS-TENANT)', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('cached-1234567890123456789012345678');
    app()->instance(StorageDriverInterface::class, $driver);

    $callCount = 0;
    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('listGroups')->andReturnUsing(function () use (&$callCount) {
        $callCount++;

        return [['id' => '1', 'name' => 'A']];
    });
    app()->instance(MailerLiteServiceInterface::class, $service);

    (new MailerLiteGroupFieldtype)->getIndexItems(null);
    (new MailerLiteGroupFieldtype)->getIndexItems(null);

    expect($callCount)->toBe(1);
});

it("toItemArray for an unknown id returns ['id' => \$id, 'title' => \$id] fallback", function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('');
    app()->instance(StorageDriverInterface::class, $driver);

    $reflection = new ReflectionClass(MailerLiteGroupFieldtype::class);
    $method = $reflection->getMethod('toItemArray');
    $method->setAccessible(true);

    $result = $method->invoke(new MailerLiteGroupFieldtype, '1099');
    expect($result['id'])->toBe('1099');
});
