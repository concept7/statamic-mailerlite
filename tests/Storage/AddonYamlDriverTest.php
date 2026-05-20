<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Storage\AddonYamlDriver;
use Concept7\StatamicMailerLite\Storage\Exceptions\MailerLiteStorageException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Statamic\Facades\Addon;
use Statamic\Facades\YAML;

beforeEach(function () {
    // Reset addon settings between tests so disk state from a previous test
    // (api_key cipher, forms array) does not leak. RESEARCH §Pitfall 1 warning sign.
    $addon = Addon::get('concept7/statamic-mailerlite');
    $addon->settings()->set('api_key', null)->set('forms', null)->save();
});

it('returns empty string when no API key has been saved', function () {
    $driver = new AddonYamlDriver;

    expect($driver->getApiKey())->toBe('');
});

it('returns empty array for unknown form handle', function () {
    $driver = new AddonYamlDriver;

    expect($driver->getFormConfig('nonexistent'))->toBe([]);
    expect($driver->allFormConfigs())->toBe([]);
});

it('saves API key as ciphertext on disk and reads it back as plaintext', function () {
    // Covers STOR-04 + success criterion #1 (raw YAML returns ciphertext, not plaintext).
    $driver = new AddonYamlDriver;

    $driver->saveApiKey('ml-secret-12345');

    // Round-trip via interface returns plaintext.
    expect($driver->getApiKey())->toBe('ml-secret-12345');

    // Compute the YAML path the same way the driver does (NOT hardcoded — Pitfall 5).
    $path = Addon::get('concept7/statamic-mailerlite')->settings()->path();
    $raw = YAML::file($path)->parse();

    // Raw on-disk YAML must NOT contain the plaintext key.
    expect($raw['api_key'])->not->toBe('ml-secret-12345');
    // Laravel Crypt payloads are base64-encoded JSON ({"iv":"..."} → starts with "ey").
    expect($raw['api_key'])->toStartWith('eyJ');
});

it('returns empty string and logs a warning when ciphertext is corrupt', function () {
    // Covers D-06 + T-DECRYPT-FAIL-LEAK mitigation.
    Log::spy();

    // Inject corrupt ciphertext directly via Statamic Settings API (bypasses driver).
    Addon::get('concept7/statamic-mailerlite')
        ->settings()
        ->set('api_key', 'definitely-not-valid-ciphertext')
        ->save();

    $driver = new AddonYamlDriver;

    expect($driver->getApiKey())->toBe('');

    Log::shouldHaveReceived('warning')
        ->withArgs(fn ($msg) => str_contains((string) $msg, 'API key could not be decrypted'));
});

it('throws MailerLiteStorageException with previous when persistence fails', function () {
    // Covers D-13 loud-write contract.
    Crypt::shouldReceive('encryptString')->andThrow(new RuntimeException('boom'));

    $driver = new AddonYamlDriver;

    try {
        $driver->saveApiKey('foo');
        $this->fail('Expected MailerLiteStorageException to be thrown');
    } catch (MailerLiteStorageException $e) {
        expect($e->getMessage())->toContain('Failed to persist MailerLite API key');
        expect($e->getPrevious())->toBeInstanceOf(RuntimeException::class);
        expect($e->getPrevious()->getMessage())->toBe('boom');
    }
});

it('round-trips form config via the same handle', function () {
    // Covers STOR-05 + success criterion #2 + D-02 typed array shape.
    $config = [
        'enabled' => true,
        'groups' => ['group-123', 'group-456'],
        'fields' => [
            ['form_field' => 'email', 'mailerlite_field' => 'email'],
            ['form_field' => 'name', 'mailerlite_field' => 'name'],
        ],
    ];

    $driver = new AddonYamlDriver;
    $driver->saveFormConfig('contact', $config);

    expect($driver->getFormConfig('contact'))->toBe($config);
    expect($driver->getFormConfig('newsletter'))->toBe([]); // unrelated handle stays empty
});

it('returns lenient defaults from read methods when Addon::get returns null (D-12)', function () {
    // Covers WR-01: read path must never throw if the addon manifest hasn't been
    // loaded yet (theoretical CP boot-order edge). saveApiKey/saveFormConfig stay
    // loud per D-13 — exercised by the matching write-path expectations below.
    Addon::shouldReceive('get')->andReturn(null);

    $driver = new AddonYamlDriver;

    expect($driver->getApiKey())->toBe('');
    expect($driver->getFormConfig('any'))->toBe([]);
    expect($driver->allFormConfigs())->toBe([]);
});

it('throws MailerLiteStorageException from write methods when Addon::get returns null (D-13)', function () {
    // D-13 loud-write contract: writes must surface a clear error when the
    // manifest is unreachable instead of silently swallowing the call.
    Addon::shouldReceive('get')->andReturn(null);

    $driver = new AddonYamlDriver;

    try {
        $driver->saveApiKey('foo');
        $this->fail('Expected MailerLiteStorageException for saveApiKey');
    } catch (MailerLiteStorageException $e) {
        expect($e->getMessage())->toContain('addon manifest is not loaded');
    }

    try {
        $driver->saveFormConfig('contact', ['enabled' => true]);
        $this->fail('Expected MailerLiteStorageException for saveFormConfig');
    } catch (MailerLiteStorageException $e) {
        expect($e->getMessage())->toContain('addon manifest is not loaded');
        expect($e->getMessage())->toContain('contact');
    }
});

it('keeps multiple form configs separately keyed by handle', function () {
    $contactConfig = [
        'enabled' => true,
        'groups' => ['contact-group'],
        'fields' => [['form_field' => 'email', 'mailerlite_field' => 'email']],
    ];
    $newsletterConfig = [
        'enabled' => false,
        'groups' => ['newsletter-group'],
        'fields' => [['form_field' => 'email', 'mailerlite_field' => 'email']],
    ];

    $driver = new AddonYamlDriver;
    $driver->saveFormConfig('contact', $contactConfig);
    $driver->saveFormConfig('newsletter', $newsletterConfig);

    expect($driver->allFormConfigs())->toHaveKeys(['contact', 'newsletter']);
    expect($driver->getFormConfig('contact'))->toBe($contactConfig);
    expect($driver->getFormConfig('newsletter'))->toBe($newsletterConfig);
});
