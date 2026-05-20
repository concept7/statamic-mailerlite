<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Activity\ActivityLogEntry;
use Concept7\StatamicMailerLite\Activity\ActivityLogger;
use Concept7\StatamicMailerLite\Activity\PayloadRedactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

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
    expect($params)->toHaveCount(6);
    expect($params[0]->getName())->toBe('tenantId');
    expect((string) $params[0]->getType())->toBe('?string');
    expect($params[1]->getName())->toBe('formHandle');
    expect((string) $params[1]->getType())->toBe('string');
    expect($params[2]->getName())->toBe('submissionId');
    expect((string) $params[2]->getType())->toBe('?string');
    expect($params[3]->getName())->toBe('status');
    expect((string) $params[3]->getType())->toBe('string');
    expect($params[4]->getName())->toBe('payload');
    expect((string) $params[4]->getType())->toBe('array');
    expect($params[5]->getName())->toBe('errorMessage');
    expect((string) $params[5]->getType())->toBe('?string');
    expect((string) $method->getReturnType())->toBe('void');
});

it('persists a success row with all six columns populated and payload as array', function (): void {
    $logger = app(ActivityLogger::class);

    $logger->log(
        tenantId: null,
        formHandle: 'contact',
        submissionId: 'sub-001',
        status: 'success',
        payload: ['email' => 'jane@example.com', 'fields' => ['name' => 'Jane']],
        errorMessage: null,
    );

    $entries = ActivityLogEntry::all();
    expect($entries)->toHaveCount(1);

    $row = $entries->first();
    expect($row->tenant_id)->toBeNull();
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
        tenantId: null,
        formHandle: 'newsletter',
        submissionId: 'sub-002',
        status: 'transient_failure',
        payload: ['email' => 'a@b.com'],
        errorMessage: 'connection timeout',
    );

    $row = ActivityLogEntry::query()->where('status', 'transient_failure')->first();
    expect($row)->not->toBeNull();
    expect($row->error_message)->toBe('connection timeout');
    expect($row->status)->toBe('transient_failure');
});

it('persists a permanent_failure row with null submissionId', function (): void {
    $logger = app(ActivityLogger::class);

    $logger->log(
        tenantId: 'tenant-zeta',
        formHandle: 'support',
        submissionId: null,
        status: 'permanent_failure',
        payload: [],
        errorMessage: 'API key not configured',
    );

    $row = ActivityLogEntry::query()->where('status', 'permanent_failure')->first();
    expect($row)->not->toBeNull();
    expect($row->submission_id)->toBeNull();
    expect($row->tenant_id)->toBe('tenant-zeta');
    expect($row->error_message)->toBe('API key not configured');
});

it('redacts the payload before persistence', function (): void {
    $logger = app(ActivityLogger::class);

    $logger->log(
        tenantId: null,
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

    $row = ActivityLogEntry::query()->where('submission_id', 'sub-redact')->first();
    expect($row)->not->toBeNull();
    expect($row->payload)->toBe(['email' => 'jane@example.com', 'name' => 'Jane']);
    expect($row->payload)->not->toHaveKey('password');
    expect($row->payload)->not->toHaveKey('token');
});

it('writes new rows for each call (append-only — D-17)', function (): void {
    $logger = app(ActivityLogger::class);

    $logger->log(null, 'a', 'sub-1', 'transient_failure', [], 'temp');
    $logger->log(null, 'a', 'sub-1', 'success', [], null);

    $rows = ActivityLogEntry::query()->where('submission_id', 'sub-1')->get();
    expect($rows)->toHaveCount(2);
    expect($rows->pluck('status')->all())->toContain('transient_failure', 'success');
});

it('does not swallow exceptions when persistence fails (RESEARCH §Threat-pattern)', function (): void {
    // WR-02 fix: wrap Schema::drop in a try/finally so the migration is
    // re-applied at the end of the test regardless of pass/fail. Previously
    // this test relied on RefreshDatabase recreating the table on the NEXT
    // test, but (a) Pest can be configured to randomize order, breaking
    // that assumption, and (b) Schema::drop is DDL — under different DB
    // drivers it may not be rolled back inside the transaction. The
    // try/finally restores the table inside this test's own scope.

    Schema::drop('mailerlite_activity_log');

    try {
        $logger = app(ActivityLogger::class);

        // QueryException is the concrete type Eloquent surfaces on INSERT against
        // a missing table. We use `\Exception` (the parent class — toThrow()'s
        // class_exists() check requires a class, not an interface like \Throwable)
        // to assert any exception bubbles out. The point is: the logger does NOT
        // catch (RESEARCH §Threat-pattern — silent failure would mask sync failures).
        expect(
            fn () => $logger->log(null, 'a', 'sub-x', 'success', [], null),
        )->toThrow(Exception::class);
    } finally {
        // Re-run the addon's migration so subsequent tests (under any order)
        // see the table. RefreshDatabase migrates fresh between tests in
        // theory, but Schema::drop happened OUTSIDE the test transaction
        // (DDL is auto-committed), so without explicit re-creation here the
        // next test would crash on missing-table.
        Artisan::call('migrate', [
            '--path' => 'addons/concept7/statamic-mailerlite/database/migrations',
            '--realpath' => false,
            '--force' => true,
        ]);
    }
});
