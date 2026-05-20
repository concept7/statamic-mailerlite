<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\MailerLite\Contracts\MailerLiteServiceInterface;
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
 * Helper: build a real SdkHttpException with the requested HTTP status code
 * configured against the subscribers endpoint.
 */
function makeSubscribersSdkHttpException(int $statusCode, string $reasonPhrase = 'Error'): SdkHttpException
{
    $request = Mockery::mock(RequestInterface::class);
    $request->shouldReceive('getRequestTarget')->andReturn('/api/subscribers');
    $request->shouldReceive('getMethod')->andReturn('POST');

    $response = Mockery::mock(ResponseInterface::class);
    $response->shouldReceive('getStatusCode')->andReturn($statusCode);
    $response->shouldReceive('getReasonPhrase')->andReturn($reasonPhrase);

    return new SdkHttpException($request, $response);
}

it('exposes upsertSubscriber and a constructor with optional clientFactory test seam (WR-01)', function (): void {
    $reflection = new ReflectionClass(MailerLiteService::class);

    expect($reflection->isFinal())->toBeTrue();

    // WR-01 — constructor now exists with a single optional ?Closure parameter
    // (test seam). Production code resolves via the container without args.
    $constructor = $reflection->getConstructor();
    expect($constructor)->not->toBeNull();
    $params = $constructor->getParameters();
    expect($params)->toHaveCount(1);
    expect($params[0]->getName())->toBe('clientFactory');
    expect($params[0]->isOptional())->toBeTrue();

    $publicMethods = array_filter(
        $reflection->getMethods(ReflectionMethod::IS_PUBLIC),
        fn (ReflectionMethod $m): bool => ! $m->isConstructor(),
    );
    $names = array_map(fn (ReflectionMethod $m): string => $m->getName(), $publicMethods);
    // Phase 3 Plan 01 adds ping(), listFields(), listGroups() to the contract.
    expect(array_values($names))->toBe(['upsertSubscriber', 'ping', 'listFields', 'listGroups']);
});

it('resolves the interface as a singleton bound to the concrete class (D-20 + checker I-001)', function (): void {
    // Plan 02-01 binds singleton(MailerLiteServiceInterface::class, MailerLiteService::class).
    // The interface is what Plan 04's Job type-hints; the concrete class cannot be
    // mocked (final). Repeat resolution returns the same instance, and that instance
    // is the concrete MailerLiteService.
    $first = app(MailerLiteServiceInterface::class);
    $second = app(MailerLiteServiceInterface::class);

    expect($second)->toBe($first);
    expect($first)->toBeInstanceOf(MailerLiteService::class);
});

it('declares the locked upsertSubscriber signature: (string, string, array, array, ?string): array', function (): void {
    $method = new ReflectionMethod(MailerLiteService::class, 'upsertSubscriber');
    $params = $method->getParameters();

    expect($params)->toHaveCount(5);
    expect($params[0]->getName())->toBe('apiKey');
    expect((string) $params[0]->getType())->toBe('string');
    expect($params[1]->getName())->toBe('email');
    expect((string) $params[1]->getType())->toBe('string');
    expect($params[2]->getName())->toBe('fields');
    expect((string) $params[2]->getType())->toBe('array');
    expect($params[3]->getName())->toBe('groupIds');
    expect((string) $params[3]->getType())->toBe('array');
    expect($params[4]->getName())->toBe('ipAddress');
    expect((string) $params[4]->getType())->toBe('?string');
    expect((string) $method->getReturnType())->toBe('array');
});

// WR-01 — behavior tests via the clientFactory test seam. Without these, only
// reflection covered the Service and a typo like `$client->subscribes->create`
// would ship green. The factory closure receives the apiKey and returns an
// object whose `->subscribers->create($payload)` is the boundary under test.

it('WR-01: calls SDK subscribers->create with email/fields/groups/ip_address payload (SYNC-06)', function (): void {
    $subscribersEndpoint = Mockery::mock();
    $subscribersEndpoint->shouldReceive('create')
        ->once()
        ->with([
            'email' => 'jane@example.com',
            'fields' => ['name' => 'Jane'],
            'groups' => ['g-1'],
            'ip_address' => '127.0.0.1',
        ])
        ->andReturn(['status_code' => 200, 'body' => ['data' => ['id' => 'sub-x']]]);

    $client = new stdClass;
    $client->subscribers = $subscribersEndpoint;

    $service = new MailerLiteService(fn (string $apiKey): object => $client);

    $result = $service->upsertSubscriber(
        'k_live_apikey',
        'jane@example.com',
        ['name' => 'Jane'],
        ['g-1'],
        '127.0.0.1',
    );

    expect($result)->toBe(['status_code' => 200, 'body' => ['data' => ['id' => 'sub-x']]]);
});

it('WR-01: omits empty fields, empty groups, and null ip_address from the SDK payload', function (): void {
    $subscribersEndpoint = Mockery::mock();
    $subscribersEndpoint->shouldReceive('create')
        ->once()
        ->with(['email' => 'a@b.com']) // only email — nothing else
        ->andReturn(['status_code' => 200]);

    $client = new stdClass;
    $client->subscribers = $subscribersEndpoint;

    $service = new MailerLiteService(fn (string $apiKey): object => $client);

    $service->upsertSubscriber('k', 'a@b.com', [], [], null);
});

it('WR-01: passes the apiKey through to the client factory (D-11 stateless)', function (): void {
    $captured = null;

    $subscribersEndpoint = Mockery::mock();
    $subscribersEndpoint->shouldReceive('create')->andReturn(['status_code' => 200]);
    $client = new stdClass;
    $client->subscribers = $subscribersEndpoint;

    $service = new MailerLiteService(function (string $apiKey) use (&$captured, $client): object {
        $captured = $apiKey;

        return $client;
    });

    $service->upsertSubscriber('k_live_xyz', 'a@b.com', [], [], null);

    expect($captured)->toBe('k_live_xyz');
});

it('WR-01: rethrows SDK validation exception as addon validation exception preserving previous (D-12)', function (): void {
    // Build a real SDK validation exception (PSR-7 wired — the SDK constructor
    // takes RequestInterface + ResponseInterface, not a raw message).
    $stream = Mockery::mock(StreamInterface::class);
    $stream->allows('getContents')->andReturn('{"message":"The email field must be a valid email address."}');

    $response = Mockery::mock(ResponseInterface::class);
    $response->allows('getBody')->andReturn($stream);
    $response->allows('getStatusCode')->andReturn(422);

    $request = Mockery::mock(RequestInterface::class);

    $sdkException = new SdkValidationException($request, $response);

    $subscribersEndpoint = Mockery::mock();
    $subscribersEndpoint->shouldReceive('create')->andThrow($sdkException);
    $client = new stdClass;
    $client->subscribers = $subscribersEndpoint;

    $service = new MailerLiteService(fn (string $apiKey): object => $client);

    try {
        $service->upsertSubscriber('k', 'bogus', [], [], null);
        expect(false)->toBeTrue('Expected MailerLiteValidationException to be thrown');
    } catch (MailerLiteValidationException $e) {
        expect($e->getCode())->toBe(422);
        expect($e->getPrevious())->toBe($sdkException);
    }
});

it('WR-01: rethrows SDK http exception (5xx) as addon http exception preserving previous (D-12)', function (): void {
    $sdkException = makeSubscribersSdkHttpException(503, 'Service Unavailable');

    $subscribersEndpoint = Mockery::mock();
    $subscribersEndpoint->shouldReceive('create')->andThrow($sdkException);
    $client = new stdClass;
    $client->subscribers = $subscribersEndpoint;

    $service = new MailerLiteService(fn (string $apiKey): object => $client);

    try {
        $service->upsertSubscriber('k', 'a@b.com', [], [], null);
        expect(false)->toBeTrue('Expected MailerLiteHttpException to be thrown');
    } catch (MailerLiteHttpException $e) {
        expect($e->getCode())->toBe(503);
        expect($e->getPrevious())->toBe($sdkException);
    }
});

// UAT-02 regression — D-09 amended: 4xx HTTP responses from upsertSubscriber()
// are now classified as MailerLiteValidationException (permanent — no retry)
// rather than MailerLiteHttpException (transient — retry per backoff).
//
// Concrete behaviour change at the Job boundary:
//   - PRE: 401 from upsertSubscriber -> SyncSubscriberJob.handle() catches
//          MailerLiteHttpException -> result='transient_failure' -> Laravel
//          retries 3 times across [60, 300, 900]s = 18 minutes. None succeed.
//   - POST: 401 from upsertSubscriber -> SyncSubscriberJob.handle() catches
//           MailerLiteValidationException -> result='permanent_failure' ->
//           $this->fail($e) -> NO retries. Operator sees the failure once
//           in the activity log; debugging starts immediately.
//
// The semantic correctness: a 4xx means MailerLite refused this exact request.
// Repeating it with the same key/payload will produce the same 4xx. Retrying
// is wasted queue capacity and obscures the real problem (bad credentials,
// missing resource, etc.).

it('UAT-02: rethrows SDK 401 from upsertSubscriber as addon MailerLiteValidationException (permanent — no retry)', function (): void {
    $sdkException = makeSubscribersSdkHttpException(401, 'Unauthorized');

    $subscribersEndpoint = Mockery::mock();
    $subscribersEndpoint->shouldReceive('create')->andThrow($sdkException);
    $client = new stdClass;
    $client->subscribers = $subscribersEndpoint;

    $service = new MailerLiteService(fn (string $apiKey): object => $client);

    try {
        $service->upsertSubscriber('invalid-key', 'a@b.com', [], [], null);
        expect(false)->toBeTrue('Expected MailerLiteValidationException');
    } catch (MailerLiteValidationException $e) {
        expect($e->getCode())->toBe(401);
        expect($e->getPrevious())->toBe($sdkException);
    }
});

it('UAT-02: rethrows SDK 403 from upsertSubscriber as addon MailerLiteValidationException (permanent)', function (): void {
    $sdkException = makeSubscribersSdkHttpException(403, 'Forbidden');

    $subscribersEndpoint = Mockery::mock();
    $subscribersEndpoint->shouldReceive('create')->andThrow($sdkException);
    $client = new stdClass;
    $client->subscribers = $subscribersEndpoint;

    $service = new MailerLiteService(fn (string $apiKey): object => $client);

    try {
        $service->upsertSubscriber('restricted-key', 'a@b.com', [], [], null);
        expect(false)->toBeTrue('Expected MailerLiteValidationException');
    } catch (MailerLiteValidationException $e) {
        expect($e->getCode())->toBe(403);
        expect($e->getPrevious())->toBe($sdkException);
    }
});

it('UAT-02: rethrows SDK 500 from upsertSubscriber as addon MailerLiteHttpException (transient — retry)', function (): void {
    $sdkException = makeSubscribersSdkHttpException(500, 'Internal Server Error');

    $subscribersEndpoint = Mockery::mock();
    $subscribersEndpoint->shouldReceive('create')->andThrow($sdkException);
    $client = new stdClass;
    $client->subscribers = $subscribersEndpoint;

    $service = new MailerLiteService(fn (string $apiKey): object => $client);

    try {
        $service->upsertSubscriber('k', 'a@b.com', [], [], null);
        expect(false)->toBeTrue('Expected MailerLiteHttpException');
    } catch (MailerLiteHttpException $e) {
        expect($e->getCode())->toBe(500);
        expect($e->getPrevious())->toBe($sdkException);
    }
});

it('WR-01: catch-order is Validation BEFORE Http (Validation is sibling, not subclass)', function (): void {
    // SdkValidationException is a sibling of SdkHttpException (both extend
    // MailerLite\Exceptions\MailerLiteException). If the catch order were
    // reversed (Http first), Validation would never bubble to Validation.
    // We rely on this by asserting the addon validation exception is caught
    // when the SDK throws SdkValidationException — already covered above —
    // and we additionally assert the type lineage here.

    expect(is_subclass_of(SdkValidationException::class, SdkHttpException::class))->toBeFalse();
    expect(is_subclass_of(SdkHttpException::class, SdkValidationException::class))->toBeFalse();
});
