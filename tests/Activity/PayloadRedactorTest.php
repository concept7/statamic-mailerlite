<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Activity\PayloadRedactor;

it('returns empty array unchanged', function (): void {
    expect((new PayloadRedactor)->redact([]))->toBe([]);
});

it('passes safe keys through unchanged', function (): void {
    $input = ['email' => 'jane@example.com', 'name' => 'Jane', 'ip_address' => '203.0.113.7'];
    expect((new PayloadRedactor)->redact($input))->toBe($input);
});

it('strips the password key', function (): void {
    $result = (new PayloadRedactor)->redact(['email' => 'a@b.com', 'password' => 'secret123']);
    expect($result)->toBe(['email' => 'a@b.com']);
    expect($result)->not->toHaveKey('password');
});

it('strips the token key', function (): void {
    $result = (new PayloadRedactor)->redact(['email' => 'a@b.com', 'token' => 'tk_xyz']);
    expect($result)->not->toHaveKey('token');
});

it('strips the secret key', function (): void {
    $result = (new PayloadRedactor)->redact(['email' => 'a@b.com', 'secret' => 's_xyz']);
    expect($result)->not->toHaveKey('secret');
});

it('strips the card key', function (): void {
    $result = (new PayloadRedactor)->redact(['email' => 'a@b.com', 'card' => '4111-1111-1111-1111']);
    expect($result)->not->toHaveKey('card');
});

it('strips the cvv key', function (): void {
    $result = (new PayloadRedactor)->redact(['email' => 'a@b.com', 'cvv' => '123']);
    expect($result)->not->toHaveKey('cvv');
});

it('matches case-insensitively', function (): void {
    $result = (new PayloadRedactor)->redact([
        'Password' => 'a',
        'TOKEN' => 'b',
        'Secret' => 'c',
        'CARD_NUMBER' => 'd',
        'cvV2' => 'e',
        'email' => 'jane@example.com',
    ]);

    expect($result)->toBe(['email' => 'jane@example.com']);
});

it('matches substring keys (D-18 regex has no anchors)', function (): void {
    $result = (new PayloadRedactor)->redact([
        'cardNumber' => 'a',
        'password_hash' => 'b',
        'api_token' => 'c',
        'customer_secret' => 'd',
        'cvv2' => 'e',
        'email' => 'jane@example.com',
    ]);

    expect($result)->toBe(['email' => 'jane@example.com']);
});

it('does not recurse into nested arrays (shallow per D-18)', function (): void {
    $input = [
        'email' => 'jane@example.com',
        'user' => ['password' => 'leaked', 'name' => 'Jane'],
    ];

    // The top-level 'user' key is not secret-shaped, so it stays.
    // The nested 'password' is NOT touched by Phase 2's shallow redactor.
    $result = (new PayloadRedactor)->redact($input);

    expect($result)->toBe($input); // unchanged at top level
    expect($result['user']['password'])->toBe('leaked'); // nested untouched
});

it('passes integer keys (indexed array) through unchanged', function (): void {
    $input = ['safe', 'values', 'here'];
    expect((new PayloadRedactor)->redact($input))->toBe($input);
});

it('is stateless and deterministic', function (): void {
    $redactor1 = new PayloadRedactor;
    $redactor2 = new PayloadRedactor;

    $input = ['email' => 'a@b.com', 'password' => 'secret'];
    expect($redactor1->redact($input))->toBe($redactor2->redact($input));
});
