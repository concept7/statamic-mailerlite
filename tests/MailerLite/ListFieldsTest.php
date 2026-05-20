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

function makeMailerLiteClientForFields(array $sdkBodyData): object
{
    $client = Mockery::mock();
    $client->fields = Mockery::mock();
    $client->fields->shouldReceive('get')
        ->with([])
        ->andReturn(['status_code' => 200, 'body' => ['data' => $sdkBodyData]]);

    return $client;
}

/**
 * Helper: build a real SdkHttpException with the requested HTTP status code
 * configured against the fields endpoint. Mirrors PingTest::makeSdkHttpExceptionWithStatus
 * but is duplicated locally to keep each test file self-contained (Pest-style).
 */
function makeFieldsSdkHttpException(int $statusCode, string $reasonPhrase = 'Error'): SdkHttpException
{
    $request = Mockery::mock(RequestInterface::class);
    $request->shouldReceive('getRequestTarget')->andReturn('/api/fields');
    $request->shouldReceive('getMethod')->andReturn('GET');

    $response = Mockery::mock(ResponseInterface::class);
    $response->shouldReceive('getStatusCode')->andReturn($statusCode);
    $response->shouldReceive('getReasonPhrase')->andReturn($reasonPhrase);

    return new SdkHttpException($request, $response);
}

it('maps SDK body.data fields to {id, title} pairs', function (): void {
    $client = makeMailerLiteClientForFields([
        ['key' => 'first_name', 'name' => 'First Name'],
        ['key' => 'company', 'name' => 'Company'],
        ['key' => 'phone', 'name' => 'Phone'],
    ]);
    $service = new MailerLiteService(fn () => $client);

    $result = $service->listFields('valid-key');

    expect($result)->toBe([
        ['id' => 'first_name', 'title' => 'First Name'],
        ['id' => 'company', 'title' => 'Company'],
        ['id' => 'phone', 'title' => 'Phone'],
    ]);
});

it('returns empty array when account has zero custom fields (no email synth here)', function (): void {
    $client = makeMailerLiteClientForFields([]);
    $service = new MailerLiteService(fn () => $client);

    expect($service->listFields('valid-key'))->toBe([]);
});

it('falls back to using key as title when name is absent', function (): void {
    $client = makeMailerLiteClientForFields([
        ['key' => 'orphan_field'], // no `name` key
        ['key' => 'normal_field', 'name' => 'Normal Field'],
    ]);
    $service = new MailerLiteService(fn () => $client);

    expect($service->listFields('valid-key'))->toBe([
        ['id' => 'orphan_field', 'title' => 'orphan_field'],
        ['id' => 'normal_field', 'title' => 'Normal Field'],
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
    $client->fields = Mockery::mock();
    $client->fields->shouldReceive('get')->andThrow($sdkException);

    $service = new MailerLiteService(fn () => $client);

    try {
        $service->listFields('bad-key');
        expect(false)->toBeTrue('Expected MailerLiteValidationException');
    } catch (MailerLiteValidationException $e) {
        expect($e->getPrevious())->toBe($sdkException);
    }
});

// UAT-02 regression — D-09 amended: 4xx HTTP responses are PERMANENT failures.
// listFields() is called by the MailerLiteFieldFieldtype during CP form-edit
// rendering; surfacing a 401 as Validation lets the fieldtype show an
// actionable error rather than a transient "service unreachable" copy.

it('UAT-02: re-throws SDK 401 from listFields as addon MailerLiteValidationException', function (): void {
    $sdkException = makeFieldsSdkHttpException(401, 'Unauthorized');

    $client = Mockery::mock();
    $client->fields = Mockery::mock();
    $client->fields->shouldReceive('get')->andThrow($sdkException);

    $service = new MailerLiteService(fn () => $client);

    try {
        $service->listFields('invalid-key-xxx');
        expect(false)->toBeTrue('Expected MailerLiteValidationException');
    } catch (MailerLiteValidationException $e) {
        expect($e->getCode())->toBe(401);
        expect($e->getPrevious())->toBe($sdkException);
    }
});

it('UAT-02: re-throws SDK 403 from listFields as addon MailerLiteValidationException', function (): void {
    $sdkException = makeFieldsSdkHttpException(403, 'Forbidden');

    $client = Mockery::mock();
    $client->fields = Mockery::mock();
    $client->fields->shouldReceive('get')->andThrow($sdkException);

    $service = new MailerLiteService(fn () => $client);

    try {
        $service->listFields('restricted-key');
        expect(false)->toBeTrue('Expected MailerLiteValidationException');
    } catch (MailerLiteValidationException $e) {
        expect($e->getCode())->toBe(403);
        expect($e->getPrevious())->toBe($sdkException);
    }
});

it('re-throws SDK 503 from listFields as addon MailerLiteHttpException (transient — retry)', function (): void {
    $sdkException = makeFieldsSdkHttpException(503, 'Service Unavailable');

    $client = Mockery::mock();
    $client->fields = Mockery::mock();
    $client->fields->shouldReceive('get')->andThrow($sdkException);

    $service = new MailerLiteService(fn () => $client);

    try {
        $service->listFields('any-key');
        expect(false)->toBeTrue('Expected MailerLiteHttpException');
    } catch (MailerLiteHttpException $e) {
        expect($e->getCode())->toBe(503);
        expect($e->getPrevious())->toBe($sdkException);
    }
});

it('does NOT prepend synthetic email option (D-16 — that is fieldtype responsibility)', function (): void {
    $source = file_get_contents(__DIR__.'/../../src/MailerLite/MailerLiteService.php');
    $start = strpos($source, 'public function listFields(');
    $end = strpos($source, 'public function ', $start + 1);
    if ($end === false) {
        $end = strlen($source);
    }
    $body = substr($source, $start, $end - $start);

    expect(strtolower($body))->not->toContain("'email'");
    expect(strtolower($body))->not->toContain('"email"');
});

it('skips malformed SDK rows missing key (defensive against API shape drift)', function (): void {
    $client = makeMailerLiteClientForFields([
        ['name' => 'No Key'], // missing key — must be skipped
        ['key' => 'good', 'name' => 'Good'],
    ]);
    $service = new MailerLiteService(fn () => $client);

    expect($service->listFields('valid-key'))->toBe([
        ['id' => 'good', 'title' => 'Good'],
    ]);
});
