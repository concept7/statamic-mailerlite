<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Activity\ActivityLogEntry;
use Concept7\StatamicMailerLite\Activity\ActivityLogger;
use Concept7\StatamicMailerLite\MailerLite\Contracts\MailerLiteServiceInterface;
use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteHttpException;
use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteValidationException;
use Concept7\StatamicMailerLite\Storage\StorageDriverInterface;
use Concept7\StatamicMailerLite\Sync\SyncSubscriberJob;
use Concept7\StatamicMailerLite\Tests\Sync\Fixtures\TestableSyncSubscriberJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Statamic\Contracts\Forms\Form as FormContract;
use Statamic\Facades\Form;
use Statamic\Forms\Submission as StatamicSubmission;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    // Q1 Option A — tests use the in-memory `submissionData` path, so the Job's
    // `loadSubmission()` calls `Form::find($formHandle)` and then `$form->makeSubmission()`.
    // We mock the Form facade to return a Form contract whose `makeSubmission()`
    // produces a synthetic Submission (no Stache lookup required).
    $form = Mockery::mock(FormContract::class);
    $form->shouldReceive('makeSubmission')->andReturnUsing(function (): StatamicSubmission {
        return new StatamicSubmission;
    });

    Form::shouldReceive('find')->andReturn($form);
});

afterEach(function (): void {
    Mockery::close();
});

arch('SyncSubscriberJob implements ShouldQueue (SYNC-03)')
    ->expect(SyncSubscriberJob::class)
    ->toImplement(ShouldQueue::class);

it('declares constructor with exactly four public readonly parameters in the locked order', function (): void {
    $reflection = new ReflectionClass(SyncSubscriberJob::class);
    $constructor = $reflection->getConstructor();
    expect($constructor)->not->toBeNull();
    $params = $constructor->getParameters();

    expect($params)->toHaveCount(4);
    expect($params[0]->getName())->toBe('submissionId');
    expect((string) $params[0]->getType())->toBe('string');
    expect($params[1]->getName())->toBe('formHandle');
    expect((string) $params[1]->getType())->toBe('string');
    expect($params[2]->getName())->toBe('submissionData');
    expect((string) $params[2]->getType())->toBe('?array');
    expect($params[3]->getName())->toBe('tenantId');
    expect((string) $params[3]->getType())->toBe('?string');

    // All four params are public readonly (constructor promotion).
    foreach ($params as $param) {
        $property = $reflection->getProperty($param->getName());
        expect($property->isReadOnly())->toBeTrue();
        expect($property->isPublic())->toBeTrue();
    }
});

it('does NOT carry an apiKey constructor parameter (SYNC-04 — never in payload)', function (): void {
    $reflection = new ReflectionClass(SyncSubscriberJob::class);
    $constructor = $reflection->getConstructor();
    $names = array_map(fn (ReflectionParameter $p): string => $p->getName(), $constructor->getParameters());

    expect($names)->not->toContain('apiKey');
    expect($names)->not->toContain('api_key');
    expect($names)->not->toContain('mappings');
    expect($names)->not->toContain('config');
});

it('declares retry config — tries=3 and backoff=[60,300,900]', function (): void {
    $job = new SyncSubscriberJob('s-1', 'contact');

    expect($job->tries)->toBe(3);
    expect($job->backoff)->toBe([60, 300, 900]);
});

it('handles success outcome and writes one success activity_log row', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k_live_apikey');
    $driver->shouldReceive('getFormConfig')->with('contact')->andReturn([
        'enabled' => true,
        'groups' => ['group-1'],
        'fields' => [
            ['form_field' => 'name', 'mailerlite_field' => 'subscriber_name'],
        ],
    ]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('upsertSubscriber')
        ->once()
        ->with('k_live_apikey', 'jane@example.com', ['subscriber_name' => 'Jane'], ['group-1'], '203.0.113.7')
        ->andReturn(['status_code' => 200]);

    $logger = app(ActivityLogger::class);

    $job = new SyncSubscriberJob(
        submissionId: 'sub-success',
        formHandle: 'contact',
        submissionData: ['email' => 'jane@example.com', 'name' => 'Jane', 'ip_address' => '203.0.113.7'],
    );

    $job->handle($driver, $service, $logger);

    $rows = ActivityLogEntry::all();
    expect($rows)->toHaveCount(1);
    expect($rows->first()->status)->toBe('success');
    expect($rows->first()->form_handle)->toBe('contact');
    expect($rows->first()->submission_id)->toBe('sub-success');
});

it('classifies validation exception as permanent_failure and does not retry (SYNC-08 + D-09)', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k_live');
    $driver->shouldReceive('getFormConfig')->andReturn(['enabled' => true, 'groups' => [], 'fields' => []]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('upsertSubscriber')
        ->once()
        ->andThrow(new MailerLiteValidationException('Email is invalid', 422));

    $logger = app(ActivityLogger::class);

    // Use TestableSyncSubscriberJob fixture (extends SyncSubscriberJob, overrides fail()).
    // SyncSubscriberJob is non-final so this fixture can extend it (deviation from
    // Phase 1 all-classes-final pattern, justified by Mockery+final incompatibility).
    $job = new TestableSyncSubscriberJob(
        submissionId: 'sub-invalid',
        formHandle: 'contact',
        submissionData: ['email' => 'bogus', 'ip_address' => '127.0.0.1'],
    );

    // WR-04: handle() now throws AFTER calling fail() so direct callers see the
    // failure. The fixture still captures the exception in failedWith, AND the
    // throw propagates. The finally block runs before the throw (PHP guarantees
    // this), so the activity log row is still written.
    expect(fn () => $job->handle($driver, $service, $logger))
        ->toThrow(MailerLiteValidationException::class, 'Email is invalid');

    expect($job->failedWith)->toBeInstanceOf(MailerLiteValidationException::class);
    expect($job->failedWith->getMessage())->toBe('Email is invalid');

    $rows = ActivityLogEntry::all();
    expect($rows)->toHaveCount(1);
    expect($rows->first()->status)->toBe('permanent_failure');
    expect($rows->first()->error_message)->toBe('Email is invalid');
});

it('classifies http exception as transient_failure and re-throws so Laravel retries (SYNC-08 + D-09)', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k_live');
    $driver->shouldReceive('getFormConfig')->andReturn(['enabled' => true, 'groups' => [], 'fields' => []]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('upsertSubscriber')
        ->once()
        ->andThrow(new MailerLiteHttpException('Service unavailable', 503));

    $logger = app(ActivityLogger::class);

    $job = new SyncSubscriberJob(
        submissionId: 'sub-503',
        formHandle: 'contact',
        submissionData: ['email' => 'jane@example.com', 'ip_address' => '127.0.0.1'],
    );

    expect(fn () => $job->handle($driver, $service, $logger))
        ->toThrow(MailerLiteHttpException::class);

    $rows = ActivityLogEntry::all();
    expect($rows)->toHaveCount(1);
    expect($rows->first()->status)->toBe('transient_failure');
    expect($rows->first()->error_message)->toBe('Service unavailable');
});

it('short-circuits on empty API key with permanent_failure log entry (D-08 + Pitfall 1)', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn(''); // empty
    $driver->shouldReceive('getFormConfig')->andReturn(['enabled' => true, 'groups' => [], 'fields' => []]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldNotReceive('upsertSubscriber'); // SDK never called

    $logger = app(ActivityLogger::class);

    // Use TestableSyncSubscriberJob fixture (extends SyncSubscriberJob, overrides fail()).
    $job = new TestableSyncSubscriberJob(
        submissionId: 'sub-empty-key',
        formHandle: 'contact',
        submissionData: ['email' => 'a@b.com', 'ip_address' => '127.0.0.1'],
    );

    // WR-04: empty-API-key arm now throws after fail() so direct callers see it.
    expect(fn () => $job->handle($driver, $service, $logger))
        ->toThrow(MailerLiteValidationException::class, 'API key not configured');

    expect($job->failedWith)->toBeInstanceOf(MailerLiteValidationException::class);

    $rows = ActivityLogEntry::all();
    expect($rows)->toHaveCount(1);
    expect($rows->first()->status)->toBe('permanent_failure');
    expect($rows->first()->error_message)->toBe('API key not configured');
});

it('filters empty-string field values before calling the service (SYNC-07 + D-14)', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k');
    $driver->shouldReceive('getFormConfig')->andReturn([
        'enabled' => true,
        'groups' => [],
        'fields' => [
            ['form_field' => 'name', 'mailerlite_field' => 'subscriber_name'],
            ['form_field' => 'phone', 'mailerlite_field' => 'subscriber_phone'],
        ],
    ]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('upsertSubscriber')
        ->once()
        // 'phone' is empty string in submission; should NOT appear in $fields.
        ->with('k', 'a@b.com', ['subscriber_name' => 'Jane'], [], '127.0.0.1')
        ->andReturn(['status_code' => 200]);

    $job = new SyncSubscriberJob(
        submissionId: 'sub-filter',
        formHandle: 'contact',
        submissionData: ['email' => 'a@b.com', 'name' => 'Jane', 'phone' => '', 'ip_address' => '127.0.0.1'],
    );

    $job->handle($driver, $service, app(ActivityLogger::class));
});

it('forwards groups + ip_address to the service (SYNC-06)', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k');
    $driver->shouldReceive('getFormConfig')->andReturn([
        'enabled' => true,
        'groups' => ['g-1', 'g-2'],
        'fields' => [],
    ]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('upsertSubscriber')
        ->once()
        ->with('k', 'jane@example.com', [], ['g-1', 'g-2'], '203.0.113.7')
        ->andReturn(['status_code' => 200]);

    $job = new SyncSubscriberJob(
        submissionId: 'sub-grp',
        formHandle: 'contact',
        submissionData: ['email' => 'jane@example.com', 'ip_address' => '203.0.113.7'],
    );

    $job->handle($driver, $service, app(ActivityLogger::class));
});

it('uses Phase 1 D-02 form-config shape — translates form_field => mailerlite_field (D-15)', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k');
    $driver->shouldReceive('getFormConfig')->andReturn([
        'enabled' => true,
        'groups' => [],
        'fields' => [
            ['form_field' => 'name', 'mailerlite_field' => 'subscriber_name'],
            ['form_field' => 'company', 'mailerlite_field' => 'subscriber_company'],
        ],
    ]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('upsertSubscriber')
        ->once()
        ->with(
            'k',
            'a@b.com',
            ['subscriber_name' => 'Jane', 'subscriber_company' => 'Concept7'],
            [],
            '127.0.0.1',
        )
        ->andReturn(['status_code' => 200]);

    $job = new SyncSubscriberJob(
        submissionId: 'sub-d15',
        formHandle: 'contact',
        submissionData: ['email' => 'a@b.com', 'name' => 'Jane', 'company' => 'Concept7', 'ip_address' => '127.0.0.1'],
    );

    $job->handle($driver, $service, app(ActivityLogger::class));
});

it('Q1 Option A: when submissionData is non-null, does not load from disk (store: false path)', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k');
    $driver->shouldReceive('getFormConfig')->andReturn(['enabled' => true, 'groups' => [], 'fields' => []]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('upsertSubscriber')
        ->once()
        ->andReturn(['status_code' => 200]);

    $job = new SyncSubscriberJob(
        submissionId: 'in-memory-only', // would not be findable on disk
        formHandle: 'contact',
        submissionData: ['email' => 'jane@example.com', 'ip_address' => '127.0.0.1'],
    );

    // Should not throw despite submissionId not existing in any persisted form data.
    $job->handle($driver, $service, app(ActivityLogger::class));

    expect(ActivityLogEntry::query()->where('submission_id', 'in-memory-only')->count())->toBe(1);
});

it('CR-01: resolves email field name from config[email_field] when set', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k');
    $driver->shouldReceive('getFormConfig')->andReturn([
        'enabled' => true,
        'email_field' => 'email_address', // host form uses non-default field name
        'groups' => [],
        'fields' => [],
    ]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('upsertSubscriber')
        ->once()
        ->with('k', 'jane@example.com', [], [], '127.0.0.1')
        ->andReturn(['status_code' => 200]);

    $job = new SyncSubscriberJob(
        submissionId: 'sub-cr01-custom',
        formHandle: 'contact',
        submissionData: ['email_address' => 'jane@example.com', 'ip_address' => '127.0.0.1'],
    );

    $job->handle($driver, $service, app(ActivityLogger::class));

    $row = ActivityLogEntry::query()->where('submission_id', 'sub-cr01-custom')->first();
    expect($row)->not->toBeNull();
    expect($row->status)->toBe('success');
});

it('CR-01: classifies missing/empty email as permanent_failure with actionable message', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k_live');
    $driver->shouldReceive('getFormConfig')->andReturn([
        'enabled' => true,
        'email_field' => 'email_address', // host form uses this handle
        'groups' => [],
        'fields' => [],
    ]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldNotReceive('upsertSubscriber'); // SDK never called when email missing

    // Submission missing the email_address field — Job must NOT silently send email: ''
    $job = new TestableSyncSubscriberJob(
        submissionId: 'sub-cr01-missing',
        formHandle: 'contact',
        submissionData: ['name' => 'Jane', 'ip_address' => '127.0.0.1'],
    );

    // WR-04: empty-email arm now throws after fail() so direct callers see it.
    expect(fn () => $job->handle($driver, $service, app(ActivityLogger::class)))
        ->toThrow(MailerLiteValidationException::class);

    expect($job->failedWith)->toBeInstanceOf(MailerLiteValidationException::class);
    expect($job->failedWith->getMessage())->toContain('email_address');

    $row = ActivityLogEntry::query()->where('submission_id', 'sub-cr01-missing')->first();
    expect($row)->not->toBeNull();
    expect($row->status)->toBe('permanent_failure');
    expect($row->error_message)->toContain('email_address');
});

it('CR-02: classifies malformed fields[] entry (missing mailerlite_field) as permanent_failure', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k');
    $driver->shouldReceive('getFormConfig')->andReturn([
        'enabled' => true,
        'groups' => [],
        'fields' => [
            ['form_field' => 'name'], // malformed — missing mailerlite_field
        ],
    ]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldNotReceive('upsertSubscriber');

    $job = new TestableSyncSubscriberJob(
        submissionId: 'sub-cr02-malformed',
        formHandle: 'contact',
        submissionData: ['email' => 'jane@example.com', 'name' => 'Jane', 'ip_address' => '127.0.0.1'],
    );

    // WR-04: validation-catch arm throws after fail().
    expect(fn () => $job->handle($driver, $service, app(ActivityLogger::class)))
        ->toThrow(MailerLiteValidationException::class);

    expect($job->failedWith)->toBeInstanceOf(MailerLiteValidationException::class);
    expect($job->failedWith->getMessage())->toContain('Malformed');

    $row = ActivityLogEntry::query()->where('submission_id', 'sub-cr02-malformed')->first();
    expect($row)->not->toBeNull();
    expect($row->status)->toBe('permanent_failure');
});

it('CR-02: classifies malformed fields[] entry (non-string form_field) as permanent_failure', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k');
    $driver->shouldReceive('getFormConfig')->andReturn([
        'enabled' => true,
        'groups' => [],
        'fields' => [
            ['form_field' => 123, 'mailerlite_field' => 'name'], // non-string form_field
        ],
    ]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldNotReceive('upsertSubscriber');

    $job = new TestableSyncSubscriberJob(
        submissionId: 'sub-cr02-nonstring',
        formHandle: 'contact',
        submissionData: ['email' => 'jane@example.com', 'ip_address' => '127.0.0.1'],
    );

    // WR-04
    expect(fn () => $job->handle($driver, $service, app(ActivityLogger::class)))
        ->toThrow(MailerLiteValidationException::class);

    expect($job->failedWith)->toBeInstanceOf(MailerLiteValidationException::class);

    $row = ActivityLogEntry::query()->where('submission_id', 'sub-cr02-nonstring')->first();
    expect($row->status)->toBe('permanent_failure');
});

it('CR-02: classifies non-array fields config as permanent_failure', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k');
    $driver->shouldReceive('getFormConfig')->andReturn([
        'enabled' => true,
        'groups' => [],
        'fields' => 'not-an-array', // wholly malformed
    ]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldNotReceive('upsertSubscriber');

    $job = new TestableSyncSubscriberJob(
        submissionId: 'sub-cr02-notarray',
        formHandle: 'contact',
        submissionData: ['email' => 'jane@example.com', 'ip_address' => '127.0.0.1'],
    );

    // WR-04
    expect(fn () => $job->handle($driver, $service, app(ActivityLogger::class)))
        ->toThrow(MailerLiteValidationException::class);

    expect($job->failedWith)->toBeInstanceOf(MailerLiteValidationException::class);

    $row = ActivityLogEntry::query()->where('submission_id', 'sub-cr02-notarray')->first();
    expect($row->status)->toBe('permanent_failure');
});

it('CR-01: defaults to email_field=email when config omits the key (backward compat)', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k');
    $driver->shouldReceive('getFormConfig')->andReturn([
        'enabled' => true,
        // no email_field key — must default to 'email'
        'groups' => [],
        'fields' => [],
    ]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('upsertSubscriber')
        ->once()
        ->with('k', 'jane@example.com', [], [], '127.0.0.1')
        ->andReturn(['status_code' => 200]);

    $job = new SyncSubscriberJob(
        submissionId: 'sub-cr01-default',
        formHandle: 'contact',
        submissionData: ['email' => 'jane@example.com', 'ip_address' => '127.0.0.1'],
    );

    $job->handle($driver, $service, app(ActivityLogger::class));
});

it('writes payload through the redactor before persistence (D-18 chain)', function (): void {
    // This test validates that ActivityLogger.log() pipeline is invoked with the
    // payload assembled in handle(); ActivityLogger itself redacts (Plan 02-03).
    // We assert the persisted payload column does NOT contain a "password" key
    // even though the submission data DID contain one.

    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k');
    $driver->shouldReceive('getFormConfig')->andReturn([
        'enabled' => true,
        'groups' => [],
        'fields' => [
            // The 'password' field is in the form config — Job will map it.
            // ActivityLogger's redactor will strip it before DB insert.
            ['form_field' => 'password', 'mailerlite_field' => 'password'],
        ],
    ]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('upsertSubscriber')->andReturn(['status_code' => 200]);

    $job = new SyncSubscriberJob(
        submissionId: 'sub-redact',
        formHandle: 'contact',
        submissionData: ['email' => 'a@b.com', 'password' => 'leak123', 'ip_address' => '127.0.0.1'],
    );

    $job->handle($driver, $service, app(ActivityLogger::class));

    $row = ActivityLogEntry::query()->where('submission_id', 'sub-redact')->first();
    expect($row)->not->toBeNull();
    expect($row->payload)->not->toHaveKey('password'); // top-level: redacted
});

it('SYNC-XX: activity-log write failure in finally degrades to Log::warning — never propagates to submitter', function (): void {
    // Regression test for the stacked failure observed in Phase 03 UAT:
    // When activity-log INSERT fails (DB down, schema drift), the exception
    // must NOT escape the job and reach the HTTP response. The submitter
    // must see success. The failure is logged at Log::warning level instead.
    //
    // ActivityLogger is final — cannot Mockery-mock. We drop the table so the
    // real ActivityLogger.log() raises a QueryException, exercising the same
    // code path as a production DB-down scenario.

    Schema::drop('mailerlite_activity_log');

    try {
        $driver = Mockery::mock(StorageDriverInterface::class);
        $driver->shouldReceive('getApiKey')->andReturn('k_live');
        $driver->shouldReceive('getFormConfig')->andReturn([
            'enabled' => true,
            'groups' => [],
            'fields' => [],
        ]);

        $service = Mockery::mock(MailerLiteServiceInterface::class);
        $service->shouldReceive('upsertSubscriber')
            ->once()
            ->andReturn(['status_code' => 200]);

        Log::spy();

        $job = new SyncSubscriberJob(
            submissionId: 'sub-logfail',
            formHandle: 'contact',
            submissionData: ['email' => 'jane@example.com', 'ip_address' => '127.0.0.1'],
        );

        // Must NOT throw — the job handles the log failure gracefully.
        $job->handle($driver, $service, app(ActivityLogger::class));

        // A Log::warning must have been emitted with the failure context.
        Log::shouldHaveReceived('warning')
            ->once()
            ->with(
                'MailerLite activity log write failed — submission sync outcome not persisted',
                Mockery::on(function (array $context): bool {
                    return ($context['form_handle'] ?? '') === 'contact'
                        && ($context['submission_id'] ?? '') === 'sub-logfail'
                        && ($context['sync_status'] ?? '') === 'success'
                        && isset($context['log_error']);
                }),
            );
    } finally {
        // Re-create the table so subsequent tests see it. RefreshDatabase
        // migrates between tests but Schema::drop is DDL and auto-committed
        // outside the transaction — explicit re-creation is required.
        Artisan::call('migrate', [
            '--path' => 'addons/concept7/statamic-mailerlite/database/migrations',
            '--realpath' => false,
            '--force' => true,
        ]);
    }
});

it('SYNC-XX: activity-log write failure during permanent_failure path degrades to Log::warning', function (): void {
    // The stacked-failure scenario from the UAT bug report: validation throws ->
    // catch arm sets permanent_failure -> finally tries to log -> DB is down ->
    // previously this escaped to the HTTP response. Now it must not.
    //
    // ActivityLogger is final — cannot Mockery-mock. We drop the table so the
    // real ActivityLogger.log() raises a QueryException, exercising the same
    // code path as a production DB-down scenario. The validation exception
    // (WR-04 re-throw) IS still surfaced; the DB exception is NOT.

    Schema::drop('mailerlite_activity_log');

    try {
        $driver = Mockery::mock(StorageDriverInterface::class);
        $driver->shouldReceive('getApiKey')->andReturn('k_live');
        $driver->shouldReceive('getFormConfig')->andReturn([
            'enabled' => true,
            'groups' => [],
            'fields' => [
                // array value where string is required — the exact real-world trigger
                ['form_field' => 'email', 'mailerlite_field' => ['email']],
            ],
        ]);

        $service = Mockery::mock(MailerLiteServiceInterface::class);
        $service->shouldNotReceive('upsertSubscriber');

        Log::spy();

        $job = new TestableSyncSubscriberJob(
            submissionId: 'sub-stacked',
            formHandle: 'contact',
            submissionData: ['email' => 'jane@example.com', 'ip_address' => '127.0.0.1'],
        );

        // The validation exception (permanent_failure) IS still re-thrown (WR-04) —
        // the job signals failure to the queue worker. But the DB exception from the
        // log write must NOT replace or wrap it.
        expect(fn () => $job->handle($driver, $service, app(ActivityLogger::class)))
            ->toThrow(MailerLiteValidationException::class, 'Malformed fields[0]');

        Log::shouldHaveReceived('warning')
            ->once()
            ->with(
                'MailerLite activity log write failed — submission sync outcome not persisted',
                Mockery::on(function (array $context): bool {
                    return ($context['sync_status'] ?? '') === 'permanent_failure'
                        && isset($context['log_error']);
                }),
            );
    } finally {
        Artisan::call('migrate', [
            '--path' => 'addons/concept7/statamic-mailerlite/database/migrations',
            '--realpath' => false,
            '--force' => true,
        ]);
    }
});

// ─── Phase 04 CP-05 — Post-mapped retry payload (T-04-RETRY-DOUBLE-MAP) ────────

it('skips mapFields when submissionData is post-mapped — uses fields/groups/email/ip_address directly', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k_live');
    $driver->shouldReceive('getFormConfig')->andReturn([
        'enabled' => true,
        'fields' => [['form_field' => 'name', 'mailerlite_field' => 'subscriber_name']],
        'groups' => ['g_from_config_should_not_be_used'],
    ]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('upsertSubscriber')
        ->once()
        ->with('k_live', 'a@b.com', ['ml_first' => 'Jane'], ['g_stored_1'], '1.2.3.4')
        ->andReturn(['status_code' => 200]);

    $job = new SyncSubscriberJob(
        submissionId: 'retry-xxx',
        formHandle: 'contact',
        submissionData: [
            'email' => 'a@b.com',
            'fields' => ['ml_first' => 'Jane'],
            'groups' => ['g_stored_1'],
            'ip_address' => '1.2.3.4',
        ],
    );

    $job->handle($driver, $service, app(ActivityLogger::class));
});

it('post-mapped path still writes a success activity_log row in the finally block', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k');
    $driver->shouldReceive('getFormConfig')->andReturn(['enabled' => true, 'fields' => [], 'groups' => []]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('upsertSubscriber')->once()->andReturn(['status_code' => 200]);

    $job = new SyncSubscriberJob(
        submissionId: 'retry-yyy',
        formHandle: 'contact',
        submissionData: ['email' => 'a@b.com', 'fields' => [], 'groups' => [], 'ip_address' => null],
    );

    $job->handle($driver, $service, app(ActivityLogger::class));

    $row = ActivityLogEntry::query()->where('submission_id', 'retry-yyy')->first();
    expect($row)->not->toBeNull();
    expect($row->status)->toBe('success');
});

it('post-mapped path raises permanent_failure when email key is empty in the stored payload', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k');
    $driver->shouldReceive('getFormConfig')->andReturn(['enabled' => true, 'fields' => [], 'groups' => []]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldNotReceive('upsertSubscriber');

    $job = new TestableSyncSubscriberJob(
        submissionId: 'retry-empty-email',
        formHandle: 'contact',
        submissionData: ['email' => '', 'fields' => [], 'groups' => [], 'ip_address' => null],
    );

    expect(fn () => $job->handle($driver, $service, app(ActivityLogger::class)))
        ->toThrow(MailerLiteValidationException::class);

    $row = ActivityLogEntry::query()->where('submission_id', 'retry-empty-email')->first();
    expect($row)->not->toBeNull();
    expect($row->status)->toBe('permanent_failure');
    expect($row->error_message)->toContain('empty email');
});

it('post-mapped detection requires fields to be an array — string fields fall through to mapFields', function (): void {
    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k');
    $driver->shouldReceive('getFormConfig')->andReturn(['enabled' => true, 'fields' => [], 'groups' => []]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('upsertSubscriber')
        ->once()
        ->with('k', 'a@b.com', [], [], '1.2.3.4')
        ->andReturn(['status_code' => 200]);

    $job = new SyncSubscriberJob(
        submissionId: 'edge-string-fields',
        formHandle: 'contact',
        submissionData: ['email' => 'a@b.com', 'fields' => 'this-is-a-string-not-an-array', 'ip_address' => '1.2.3.4'],
    );

    $job->handle($driver, $service, app(ActivityLogger::class));
});
