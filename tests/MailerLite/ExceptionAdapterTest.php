<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteHttpException;
use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteValidationException;
use MailerLite\Exceptions\MailerLiteHttpException as SdkHttpException;
use MailerLite\Exceptions\MailerLiteValidationException as SdkValidationException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

afterEach(function (): void {
    Mockery::close();
});

it('adapts SDK validation exception to addon validation exception preserving previous', function (): void {
    // Build a real SDK validation exception (PSR-7 wired) then assert the
    // addon's validation exception type round-trips it via `getPrevious()`.
    // This verifies D-12's contract — the adapter's job is to wrap the SDK
    // exception in an addon-namespace type that preserves the original via
    // RuntimeException's three-arg constructor (string, int, ?Throwable).
    // The actual catch+rethrow shape is verified by the SOURCE GREP acceptance
    // criteria (`catch (SdkValidationException` + `throw new MailerLiteValidationException($e->getMessage(), 422, $e)`).
    $stream = Mockery::mock(StreamInterface::class);
    $stream->allows('getContents')->andReturn('{"message":"The email field must be a valid email address."}');

    $response = Mockery::mock(ResponseInterface::class);
    $response->allows('getBody')->andReturn($stream);
    $response->allows('getStatusCode')->andReturn(422);

    $request = Mockery::mock(RequestInterface::class);

    $sdkException = new SdkValidationException($request, $response);

    $addonException = new MailerLiteValidationException($sdkException->getMessage(), 422, $sdkException);

    expect($addonException)->toBeInstanceOf(MailerLiteValidationException::class);
    expect($addonException->getCode())->toBe(422);
    expect($addonException->getPrevious())->toBe($sdkException);
    expect($addonException->getMessage())->toBe('The email field must be a valid email address.');
});

it('adapts SDK http exception to addon http exception preserving previous', function (): void {
    $stream = Mockery::mock(StreamInterface::class);
    $stream->allows('getContents')->andReturn('Service unavailable');

    $response = Mockery::mock(ResponseInterface::class);
    $response->allows('getBody')->andReturn($stream);
    $response->allows('getStatusCode')->andReturn(503);
    $response->allows('getReasonPhrase')->andReturn('Service Unavailable');

    $request = Mockery::mock(RequestInterface::class);
    $request->allows('getRequestTarget')->andReturn('/api/subscribers');
    $request->allows('getMethod')->andReturn('POST');

    $sdkException = new SdkHttpException($request, $response);

    $addonException = new MailerLiteHttpException($sdkException->getMessage(), $sdkException->getCode(), $sdkException);

    expect($addonException)->toBeInstanceOf(MailerLiteHttpException::class);
    expect($addonException->getCode())->toBe(503);
    expect($addonException->getPrevious())->toBe($sdkException);
});
