<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Activity\ActivityLogEntry;
use Concept7\StatamicMailerLite\Activity\ActivityLogger;
use Concept7\StatamicMailerLite\Activity\ActivityLogStore;
use Concept7\StatamicMailerLite\Activity\PayloadRedactor;

beforeEach(function (): void {
    ActivityLogStore::clear();
});

afterEach(function (): void {
    ActivityLogStore::clear();
    ActivityLogStore::$pathOverride = null;
});

it('resolves ActivityLogger as a singleton via the container', function (): void {
    $first = app(ActivityLogger::class);
    $second = app(ActivityLogger::class);

    expect($second)->toBe($first);
    expect($first)->toBeInstanceOf(ActivityLogger::class);
});

it('declares constructor taking private readonly PayloadRedactor', function (): void {
    $reflection = new ReflectionClass(ActivityLogger::class);
    $constructor = $reflection->getConstructor();

    expect($constructor)->not->toBeNull();
    $params = $constructor->getParameters();
    expect($params)->toHaveCount(1);
    expect($params[0]->getName())->toBe('redactor');
    expect((string) $params[0]->getType())->toBe(PayloadRedactor::class);

    $property = $reflection->getProperty('redactor');
    expect($property->isReadOnly())->toBeTrue();
    expect($property->isPrivate())->toBeTrue();
});

it('exposes log as the only public method with the locked six-parameter signature', function (): void {
    $reflection = new ReflectionClass(ActivityLogger::class);

    expect($reflection->isFinal())->toBeTrue();

    $publicMethods = array_filter(
        $reflection->getMethods(ReflectionMethod::IS_PUBLIC),
        fn (ReflectionMethod $m): bool => ! $m->isConstructor(),
    );
    $names = array_map(fn (ReflectionMethod $m): string => $m->getName(), $publicMethods);
    expect(array_values($names))->toBe(['log']);

    $method = new ReflectionMethod(ActivityLogger::class, 'log');
    $params = $method->getParameters();
    expect($params)->toHaveCount(5);
    expect($params[0]->getName())->toBe('formHandle');
    expect((string) $params[0]->getType())->toBe('string');
    expect($params[1]->getName())->toBe('submissionId');
    expect((string) $params[1]->getType())->toBe('?string');
    expect($params[2]->getName())->toBe('status');
    expect((string) $params[2]->getType())->toBe('string');
    expect($params[3]->getName())->toBe('payload');
    expect((string) $params[3]->getType())->toBe('array');
    expect($params[4]->getName())->toBe('errorMessage');
    expect((string) $params[4]->getType())->toBe('?string');
    expect((string) $method->getReturnType())->toBe('void');
});

it('persists a success row with all six columns populated and payload as array', function (): void {
    $logger = app(ActivityLogger::class);

    $logger->log(
        formHandle: 'contact',
        submissionId: 'sub-001',
        status: 'success',
        payload: ['email' => 'jane@example.com', 'fields' => ['name' => 'Jane']],
        errorMessage: null,
    );

    $entries = ActivityLogEntry::all();
    expect($entries)->toHaveCount(1);

    $row = $entries->first();
    expect($row->form_handle)->toBe('contact');
    expect($row->submission_id)->toBe('sub-001');
    expect($row->status)->toBe('success');
    expect($row->payload)->toBe(['email' => 'jane@example.com', 'fields' => ['name' => 'Jane']]);
    expect($row->error_message)->toBeNull();
    expect($row->id)->toBeString()->not->toBeEmpty();
    expect($row->created_at)->not->toBeNull();
});

it('persists a transient_failure row with errorMessage', function (): void {
    $logger = app(ActivityLogger::class);

    $logger->log(
        formHandle: 'newsletter',
        submissionId: 'sub-002',
        status: 'transient_failure',
        payload: ['email' => 'a@b.com'],
        errorMessage: 'connection timeout',
    );

    $row = ActivityLogEntry::all()->firstWhere('status', 'transient_failure');
    expect($row)->not->toBeNull();
    expect($row->error_message)->toBe('connection timeout');
    expect($row->status)->toBe('transient_failure');
});

it('persists a permanent_failure row with null submissionId', function (): void {
    $logger = app(ActivityLogger::class);

    $logger->log(
        formHandle: 'support',
        submissionId: null,
        status: 'permanent_failure',
        payload: [],
        errorMessage: 'API key not configured',
    );

    $row = ActivityLogEntry::all()->firstWhere('status', 'permanent_failure');
    expect($row)->not->toBeNull();
    expect($row->submission_id)->toBeNull();
    expect($row->error_message)->toBe('API key not configured');
});

it('redacts the payload before persistence', function (): void {
    $logger = app(ActivityLogger::class);

    $logger->log(
        formHandle: 'signup',
        submissionId: 'sub-redact',
        status: 'success',
        payload: [
            'email' => 'jane@example.com',
            'password' => 'super_secret_123',
            'token' => 'tk_xxx',
            'name' => 'Jane',
        ],
        errorMessage: null,
    );

    $row = ActivityLogEntry::all()->firstWhere('submission_id', 'sub-redact');
    expect($row)->not->toBeNull();
    expect($row->payload)->toBe(['email' => 'jane@example.com', 'name' => 'Jane']);
    expect($row->payload)->not->toHaveKey('password');
    expect($row->payload)->not->toHaveKey('token');
});

it('writes new rows for each call (append-only — D-17)', function (): void {
    $logger = app(ActivityLogger::class);

    $logger->log('a', 'sub-1', 'transient_failure', [], 'temp');
    $logger->log('a', 'sub-1', 'success', [], null);

    $rows = ActivityLogEntry::all()->where('submission_id', 'sub-1');
    expect($rows)->toHaveCount(2);
    expect($rows->pluck('status')->all())->toContain('transient_failure', 'success');
});

it('does not swallow exceptions when persistence fails', function (): void {
    // Point the store at an unwritable path. file_put_contents() on a path
    // whose parent directory is a regular file (not a directory) raises a
    // Warning + returns false; Laravel's error handler escalates to ErrorException.
    // The logger MUST NOT catch — silent failure would mask sync failures
    // (Phase 2 RESEARCH §Threat-pattern).
    $blocker = tempnam(sys_get_temp_dir(), 'ml-block-');
    expect($blocker)->toBeString();

    // Make the parent of our target path point at a regular file so writes fail.
    ActivityLogStore::$pathOverride = $blocker.'/activity-log.jsonl';

    $logger = app(ActivityLogger::class);

    expect(
        fn () => $logger->log('a', 'sub-x', 'success', [], null),
    )->toThrow(Exception::class);

    @unlink($blocker);
});
