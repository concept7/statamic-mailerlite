<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

it('registers the mailerlite-retry rate limiter after provider boot', function (): void {
    $limiter = RateLimiter::limiter('mailerlite-retry');

    expect($limiter)->not->toBeNull();
    expect(is_callable($limiter))->toBeTrue();
});

it('the mailerlite-retry limiter returns Limit::perMinute(5) keyed by user id', function (): void {
    $limiter = RateLimiter::limiter('mailerlite-retry');

    $user = new class
    {
        public function getAuthIdentifier(): string
        {
            return '42';
        }
    };

    $request = Mockery::mock(Request::class);
    $request->shouldReceive('user')->andReturn($user);

    $limit = $limiter($request);

    expect($limit)->toBeInstanceOf(Limit::class);
    expect($limit->maxAttempts)->toBe(5);
    expect($limit->decaySeconds)->toBe(60);
    expect($limit->key)->toContain('42');
});

it('the mailerlite-retry limiter handles a null user defensively', function (): void {
    $limiter = RateLimiter::limiter('mailerlite-retry');

    $request = Mockery::mock(Request::class);
    $request->shouldReceive('user')->andReturn(null);

    $limit = $limiter($request);
    expect($limit)->toBeInstanceOf(Limit::class);
});

afterEach(function (): void {
    Mockery::close();
});
