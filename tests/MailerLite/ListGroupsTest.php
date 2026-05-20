<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteHttpException;
use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteValidationException;
use Concept7\StatamicMailerLite\MailerLite\MailerLiteService;
use MailerLite\Exceptions\MailerLiteHttpException as SdkHttpException;
use MailerLite\Exceptions\MailerLiteValidationException as SdkValidationException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

afterEach(function (): void {
    Mockery::close();
});

function makeMailerLiteClientForGroups(array $sdkBodyData): object
{
    $client = Mockery::mock();
    $client->groups = Mockery::mock();
    $client->groups->shouldReceive('get')
        ->with([])
        ->andReturn(['status_code' => 200, 'body' => ['data' => $sdkBodyData]]);

    return $client;
}

/**
 * Helper: build a real SdkHttpException with the requested HTTP status code
 * configured against the groups endpoint.
 */
function makeGroupsSdkHttpException(int $statusCode, string $reasonPhrase = 'Error'): SdkHttpException
{
    $request = Mockery::mock(RequestInterface::class);
    $request->shouldReceive('getRequestTarget')->andReturn('/api/groups');
    $request->shouldReceive('getMethod')->andReturn('GET');

    $response = Mockery::mock(ResponseInterface::class);
    $response->shouldReceive('getStatusCode')->andReturn($statusCode);
    $response->shouldReceive('getReasonPhrase')->andReturn($reasonPhrase);

    return new SdkHttpException($request, $response);
}

it('maps SDK body.data groups to {id, name} pairs', function (): void {
    $client = makeMailerLiteClientForGroups([
        ['id' => '1001', 'name' => 'Newsletter'],
        ['id' => '1002', 'name' => 'Customers'],
    ]);
    $service = new MailerLiteService(fn () => $client);

    $result = $service->listGroups('valid-key');

    expect($result)->toBe([
        ['id' => '1001', 'name' => 'Newsletter'],
        ['id' => '1002', 'name' => 'Customers'],
    ]);
});

it('returns empty array when account has zero groups', function (): void {
    $client = makeMailerLiteClientForGroups([]);
    $service = new MailerLiteService(fn () => $client);

    expect($service->listGroups('valid-key'))->toBe([]);
});

it('skips malformed rows missing id or name', function (): void {
    $client = makeMailerLiteClientForGroups([
        ['id' => '1001'],            // missing name
        ['name' => 'Orphan'],        // missing id
        ['id' => '1003', 'name' => 'Good'],
    ]);
    $service = new MailerLiteService(fn () => $client);

    expect($service->listGroups('valid-key'))->toBe([
        ['id' => '1003', 'name' => 'Good'],
    ]);
});

it('re-throws SDK validation exception as addon MailerLiteValidationException', function (): void {
    $request = Mockery::mock(RequestInterface::class);
    $stream = Mockery::mock(StreamInterface::class);
    $stream->shouldReceive('getContents')->andReturn('{"message":"invalid key"}');
    $response = Mockery::mock(ResponseInterface::class);
    $response->shouldReceive('getStatusCode')->andReturn(422);
    $response->shouldReceive('getBody')->andReturn($stream);
    $sdkException = new SdkValidationException($request, $response);

    $client = Mockery::mock();
    $client->groups = Mockery::mock();
    $client->groups->shouldReceive('get')->andThrow($sdkException);

    $service = new MailerLiteService(fn () => $client);

    try {
        $service->listGroups('bad-key');
        expect(false)->toBeTrue('Expected MailerLiteValidationException');
    } catch (MailerLiteValidationException $e) {
        expect($e->getPrevious())->toBe($sdkException);
    }
});

// UAT-02 regression — D-09 amended: 4xx HTTP responses are PERMANENT failures.
// listGroups() is called by the MailerLiteGroupFieldtype during CP form-edit
// rendering; surfacing a 401 as Validation lets the fieldtype show an
// actionable error rather than a transient "service unreachable" copy.

it('UAT-02: re-throws SDK 401 from listGroups as addon MailerLiteValidationException', function (): void {
    $sdkException = makeGroupsSdkHttpException(401, 'Unauthorized');

    $client = Mockery::mock();
    $client->groups = Mockery::mock();
    $client->groups->shouldReceive('get')->andThrow($sdkException);

    $service = new MailerLiteService(fn () => $client);

    try {
        $service->listGroups('invalid-key-xxx');
        expect(false)->toBeTrue('Expected MailerLiteValidationException');
    } catch (MailerLiteValidationException $e) {
        expect($e->getCode())->toBe(401);
        expect($e->getPrevious())->toBe($sdkException);
    }
});

it('UAT-02: re-throws SDK 403 from listGroups as addon MailerLiteValidationException', function (): void {
    $sdkException = makeGroupsSdkHttpException(403, 'Forbidden');

    $client = Mockery::mock();
    $client->groups = Mockery::mock();
    $client->groups->shouldReceive('get')->andThrow($sdkException);

    $service = new MailerLiteService(fn () => $client);

    try {
        $service->listGroups('restricted-key');
        expect(false)->toBeTrue('Expected MailerLiteValidationException');
    } catch (MailerLiteValidationException $e) {
        expect($e->getCode())->toBe(403);
        expect($e->getPrevious())->toBe($sdkException);
    }
});

it('re-throws SDK 503 from listGroups as addon MailerLiteHttpException (transient — retry)', function (): void {
    $sdkException = makeGroupsSdkHttpException(503, 'Service Unavailable');

    $client = Mockery::mock();
    $client->groups = Mockery::mock();
    $client->groups->shouldReceive('get')->andThrow($sdkException);

    $service = new MailerLiteService(fn () => $client);

    try {
        $service->listGroups('any-key');
        expect(false)->toBeTrue('Expected MailerLiteHttpException');
    } catch (MailerLiteHttpException $e) {
        expect($e->getCode())->toBe(503);
        expect($e->getPrevious())->toBe($sdkException);
    }
});
