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

/**
 * Helper: build a real SdkHttpException with the requested HTTP status code.
 * The SDK's HttpException constructor calls $response->getStatusCode() to set
 * its own ::getCode() — i.e., $sdkException->getCode() == $statusCode.
 */
function makeSdkHttpExceptionWithStatus(int $statusCode, string $reasonPhrase = 'Error'): SdkHttpException
{
    $request = Mockery::mock(RequestInterface::class);
    $request->shouldReceive('getRequestTarget')->andReturn('/api/fields');
    $request->shouldReceive('getMethod')->andReturn('GET');

    $response = Mockery::mock(ResponseInterface::class);
    $response->shouldReceive('getStatusCode')->andReturn($statusCode);
    $response->shouldReceive('getReasonPhrase')->andReturn($reasonPhrase);

    return new SdkHttpException($request, $response);
}

it('returns true on 2xx response from $client->fields->get([])', function (): void {
    $sdkResponse = ['status_code' => 200, 'headers' => [], 'body' => ['data' => []]];

    $client = Mockery::mock();
    $client->fields = Mockery::mock();
    $client->fields->shouldReceive('get')
        ->once()
        ->with([])
        ->andReturn($sdkResponse);

    $service = new MailerLiteService(fn (string $apiKey) => $client);

    expect($service->ping('valid-key'))->toBeTrue();
});

it('returns true even when account has zero custom fields (SDK body.data empty)', function (): void {
    $client = Mockery::mock();
    $client->fields = Mockery::mock();
    $client->fields->shouldReceive('get')->once()->with([])->andReturn(['body' => ['data' => []]]);

    $service = new MailerLiteService(fn () => $client);

    expect($service->ping('valid-key'))->toBeTrue();
});

it('re-throws SDK validation exception as addon MailerLiteValidationException preserving previous', function (): void {
    $request = Mockery::mock(RequestInterface::class);
    $stream = Mockery::mock(StreamInterface::class);
    $stream->shouldReceive('getContents')->andReturn('{"message":"invalid key"}');
    $response = Mockery::mock(ResponseInterface::class);
    $response->shouldReceive('getStatusCode')->andReturn(422);
    $response->shouldReceive('getBody')->andReturn($stream);
    $sdkException = new SdkValidationException($request, $response);

    $client = Mockery::mock();
    $client->fields = Mockery::mock();
    $client->fields->shouldReceive('get')->once()->andThrow($sdkException);

    $service = new MailerLiteService(fn () => $client);

    try {
        $service->ping('bad-key');
        expect(false)->toBeTrue('Expected MailerLiteValidationException');
    } catch (MailerLiteValidationException $e) {
        expect($e->getCode())->toBe(422);
        expect($e->getPrevious())->toBe($sdkException);
    }
});

// UAT-02 regression — D-09 amended: 4xx HTTP responses are PERMANENT failures
// (re-classified from MailerLiteHttpException to MailerLiteValidationException).
// MailerLite returns 401 for invalid bearer tokens, 403 for forbidden actions,
// 400 for malformed requests — none of these will succeed if retried with the
// same input, so the service surfaces them as Validation (permanent) so the CP
// test-connection UI shows "Invalid API key" copy and the SyncSubscriberJob
// classifies them as permanent_failure (no retry).

it('UAT-02: re-throws SDK 401 as addon MailerLiteValidationException (invalid API key — permanent)', function (): void {
    $sdkException = makeSdkHttpExceptionWithStatus(401, 'Unauthorized');

    $client = Mockery::mock();
    $client->fields = Mockery::mock();
    $client->fields->shouldReceive('get')->once()->andThrow($sdkException);

    $service = new MailerLiteService(fn () => $client);

    try {
        $service->ping('invalid-key-xxx');
        expect(false)->toBeTrue('Expected MailerLiteValidationException');
    } catch (MailerLiteValidationException $e) {
        expect($e->getCode())->toBe(401);
        expect($e->getPrevious())->toBe($sdkException);
    }
});

it('UAT-02: re-throws SDK 403 as addon MailerLiteValidationException (forbidden — permanent)', function (): void {
    $sdkException = makeSdkHttpExceptionWithStatus(403, 'Forbidden');

    $client = Mockery::mock();
    $client->fields = Mockery::mock();
    $client->fields->shouldReceive('get')->once()->andThrow($sdkException);

    $service = new MailerLiteService(fn () => $client);

    try {
        $service->ping('restricted-key');
        expect(false)->toBeTrue('Expected MailerLiteValidationException');
    } catch (MailerLiteValidationException $e) {
        expect($e->getCode())->toBe(403);
        expect($e->getPrevious())->toBe($sdkException);
    }
});

it('UAT-02: re-throws SDK 400 as addon MailerLiteValidationException (bad request — permanent)', function (): void {
    $sdkException = makeSdkHttpExceptionWithStatus(400, 'Bad Request');

    $client = Mockery::mock();
    $client->fields = Mockery::mock();
    $client->fields->shouldReceive('get')->once()->andThrow($sdkException);

    $service = new MailerLiteService(fn () => $client);

    try {
        $service->ping('any-key');
        expect(false)->toBeTrue('Expected MailerLiteValidationException');
    } catch (MailerLiteValidationException $e) {
        expect($e->getCode())->toBe(400);
        expect($e->getPrevious())->toBe($sdkException);
    }
});

it('re-throws SDK 503 as addon MailerLiteHttpException (transient — retry)', function (): void {
    $sdkException = makeSdkHttpExceptionWithStatus(503, 'Service Unavailable');

    $client = Mockery::mock();
    $client->fields = Mockery::mock();
    $client->fields->shouldReceive('get')->once()->andThrow($sdkException);

    $service = new MailerLiteService(fn () => $client);

    try {
        $service->ping('any-key');
        expect(false)->toBeTrue('Expected MailerLiteHttpException');
    } catch (MailerLiteHttpException $e) {
        expect($e->getCode())->toBe(503);
        expect($e->getPrevious())->toBe($sdkException);
    }
});

it('UAT-02: re-throws SDK 500 as addon MailerLiteHttpException (transient — retry)', function (): void {
    $sdkException = makeSdkHttpExceptionWithStatus(500, 'Internal Server Error');

    $client = Mockery::mock();
    $client->fields = Mockery::mock();
    $client->fields->shouldReceive('get')->once()->andThrow($sdkException);

    $service = new MailerLiteService(fn () => $client);

    try {
        $service->ping('any-key');
        expect(false)->toBeTrue('Expected MailerLiteHttpException');
    } catch (MailerLiteHttpException $e) {
        expect($e->getCode())->toBe(500);
        expect($e->getPrevious())->toBe($sdkException);
    }
});

it('constructs a fresh SDK client per call (D-11 statelessness)', function (): void {
    $callCount = 0;
    $factory = function (string $apiKey) use (&$callCount) {
        $callCount++;
        $client = Mockery::mock();
        $client->fields = Mockery::mock();
        $client->fields->shouldReceive('get')->andReturn(['body' => ['data' => []]]);

        return $client;
    };

    $service = new MailerLiteService($factory);

    $service->ping('key-A');
    $service->ping('key-B');

    expect($callCount)->toBe(2);
});

it('does NOT delegate to subscribers->create (Pitfall 5 — would create real subscribers)', function (): void {
    $source = file_get_contents(
        __DIR__.'/../../src/MailerLite/MailerLiteService.php'
    );
    $pingStart = strpos($source, 'public function ping(');
    $pingEnd = strpos($source, 'public function ', $pingStart + 1);
    if ($pingEnd === false) {
        $pingEnd = strlen($source);
    }
    $pingBody = substr($source, $pingStart, $pingEnd - $pingStart);

    expect($pingBody)->not->toContain('subscribers->create');
});
