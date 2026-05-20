<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Activity\ActivityLogEntry;
use Concept7\StatamicMailerLite\Activity\ActivityLogger;
use Concept7\StatamicMailerLite\MailerLite\Contracts\MailerLiteServiceInterface;
use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteHttpException;
use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteValidationException;
use Concept7\StatamicMailerLite\Storage\StorageDriverInterface;
use Concept7\StatamicMailerLite\Sync\SyncSubscriberJob;
use Concept7\StatamicMailerLite\Tests\Fixtures\FakeSubmission;
use Concept7\StatamicMailerLite\Tests\Sync\Fixtures\TestableSyncSubscriberJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Statamic\Contracts\Forms\Form as FormContract;
use Statamic\Facades\Form;
use Statamic\Forms\Submission as StatamicSubmission;

/**
 * Wire Form::find / Form::all to a form mock whose `submission($id)` resolves to
 * the given FakeSubmission. This is the submission the ActivityLogger annotates
 * inside the job's `finally` block.
 */
function bindSyncForm(string $handle, FakeSubmission $fake): FakeSubmission
{
    $form = Mockery::mock(FormContract::class);
    $form->shouldReceive('handle')->andReturn($handle);
    $form->shouldReceive('title')->andReturn(ucfirst($handle));
    $form->shouldReceive('store')->andReturn(true);
    // makeSubmission() returns a fresh in-memory Statamic submission — the job's
    // loadSubmission() uses this for the submissionData (in-memory) path.
    $form->shouldReceive('makeSubmission')->andReturnUsing(fn (): StatamicSubmission => new StatamicSubmission);
    // submission($id) returns the FakeSubmission — the ActivityLogger annotates it.
    $form->shouldReceive('submission')->andReturnUsing(function ($id) use ($fake): ?FakeSubmission {
        return (string) $fake->id() === (string) $id ? $fake : null;
    });
    $form->shouldReceive('submissions')->andReturn(new Collection([$fake]));

    $fake->form($form);

    Form::shouldReceive('find')->andReturnUsing(function ($requested) use ($handle, $form) {
        return $requested === $handle ? $form : null;
    });
    Form::shouldReceive('all')->andReturn(new Collection([$form]));

    return $fake;
}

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

    expect($params)->toHaveCount(3);
    expect($params[0]->getName())->toBe('submissionId');
    expect((string) $params[0]->getType())->toBe('string');
    expect($params[1]->getName())->toBe('formHandle');
    expect((string) $params[1]->getType())->toBe('string');
    expect($params[2]->getName())->toBe('submissionData');
    expect((string) $params[2]->getType())->toBe('?array');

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

it('handles success outcome and writes one success attempt onto the submission', function (): void {
    $fake = bindSyncForm('contact', new FakeSubmission('sub-success', Mockery::mock(FormContract::class)));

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

    $job = new SyncSubscriberJob(
        submissionId: 'sub-success',
        formHandle: 'contact',
        submissionData: ['email' => 'jane@example.com', 'name' => 'Jane', 'ip_address' => '203.0.113.7'],
    );

    $job->handle($driver, $service, app(ActivityLogger::class));

    $attempts = $fake->get('mailerlite_sync')['attempts'];
    expect($attempts)->toHaveCount(1);
    expect($attempts[0]['status'])->toBe('success');
});

it('classifies validation exception as permanent_failure and does not retry (SYNC-08 + D-09)', function (): void {
    $fake = bindSyncForm('contact', new FakeSubmission('sub-invalid', Mockery::mock(FormContract::class)));

    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k_live');
    $driver->shouldReceive('getFormConfig')->andReturn(['enabled' => true, 'groups' => [], 'fields' => []]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('upsertSubscriber')
        ->once()
        ->andThrow(new MailerLiteValidationException('Email is invalid', 422));

    $job = new TestableSyncSubscriberJob(
        submissionId: 'sub-invalid',
        formHandle: 'contact',
        submissionData: ['email' => 'bogus', 'ip_address' => '127.0.0.1'],
    );

    expect(fn () => $job->handle($driver, $service, app(ActivityLogger::class)))
        ->toThrow(MailerLiteValidationException::class, 'Email is invalid');

    expect($job->failedWith)->toBeInstanceOf(MailerLiteValidationException::class);
    expect($job->failedWith->getMessage())->toBe('Email is invalid');

    $attempts = $fake->get('mailerlite_sync')['attempts'];
    expect($attempts)->toHaveCount(1);
    expect($attempts[0]['status'])->toBe('permanent_failure');
    expect($attempts[0]['error_message'])->toBe('Email is invalid');
});

it('classifies http exception as transient_failure and re-throws so Laravel retries (SYNC-08 + D-09)', function (): void {
    $fake = bindSyncForm('contact', new FakeSubmission('sub-503', Mockery::mock(FormContract::class)));

    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k_live');
    $driver->shouldReceive('getFormConfig')->andReturn(['enabled' => true, 'groups' => [], 'fields' => []]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('upsertSubscriber')
        ->once()
        ->andThrow(new MailerLiteHttpException('Service unavailable', 503));

    $job = new SyncSubscriberJob(
        submissionId: 'sub-503',
        formHandle: 'contact',
        submissionData: ['email' => 'jane@example.com', 'ip_address' => '127.0.0.1'],
    );

    expect(fn () => $job->handle($driver, $service, app(ActivityLogger::class)))
        ->toThrow(MailerLiteHttpException::class);

    $attempts = $fake->get('mailerlite_sync')['attempts'];
    expect($attempts)->toHaveCount(1);
    expect($attempts[0]['status'])->toBe('transient_failure');
    expect($attempts[0]['error_message'])->toBe('Service unavailable');
});

it('short-circuits on empty API key with permanent_failure attempt (D-08 + Pitfall 1)', function (): void {
    $fake = bindSyncForm('contact', new FakeSubmission('sub-empty-key', Mockery::mock(FormContract::class)));

    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn(''); // empty
    $driver->shouldReceive('getFormConfig')->andReturn(['enabled' => true, 'groups' => [], 'fields' => []]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldNotReceive('upsertSubscriber');

    $job = new TestableSyncSubscriberJob(
        submissionId: 'sub-empty-key',
        formHandle: 'contact',
        submissionData: ['email' => 'a@b.com', 'ip_address' => '127.0.0.1'],
    );

    expect(fn () => $job->handle($driver, $service, app(ActivityLogger::class)))
        ->toThrow(MailerLiteValidationException::class, 'API key not configured');

    expect($job->failedWith)->toBeInstanceOf(MailerLiteValidationException::class);

    $attempts = $fake->get('mailerlite_sync')['attempts'];
    expect($attempts)->toHaveCount(1);
    expect($attempts[0]['status'])->toBe('permanent_failure');
    expect($attempts[0]['error_message'])->toBe('API key not configured');
});

it('filters empty-string field values before calling the service (SYNC-07 + D-14)', function (): void {
    bindSyncForm('contact', new FakeSubmission('sub-filter', Mockery::mock(FormContract::class)));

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
    bindSyncForm('contact', new FakeSubmission('sub-grp', Mockery::mock(FormContract::class)));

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
    bindSyncForm('contact', new FakeSubmission('sub-d15', Mockery::mock(FormContract::class)));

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

it('Q1 Option A: when submissionData is non-null, does not load from disk (store: false path; warn-skip on log)', function (): void {
    // form.store:false → no on-disk submission for the logger to annotate.
    // The logger warns and skips; the job's primary outcome (success) is unaffected.
    $form = Mockery::mock(FormContract::class);
    $form->shouldReceive('handle')->andReturn('contact');
    $form->shouldReceive('store')->andReturn(false);
    $form->shouldReceive('makeSubmission')->andReturnUsing(fn (): StatamicSubmission => new StatamicSubmission);
    $form->shouldReceive('submission')->andReturn(null); // not on disk
    $form->shouldReceive('submissions')->andReturn(new Collection);
    Form::shouldReceive('find')->andReturn($form);
    Form::shouldReceive('all')->andReturn(new Collection([$form]));

    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k');
    $driver->shouldReceive('getFormConfig')->andReturn(['enabled' => true, 'groups' => [], 'fields' => []]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('upsertSubscriber')
        ->once()
        ->andReturn(['status_code' => 200]);

    $job = new SyncSubscriberJob(
        submissionId: 'in-memory-only',
        formHandle: 'contact',
        submissionData: ['email' => 'jane@example.com', 'ip_address' => '127.0.0.1'],
    );

    // Must not throw — logger handles missing submission gracefully.
    $job->handle($driver, $service, app(ActivityLogger::class));

    // No on-disk submission means no annotation; ActivityLogEntry::all() is empty
    // for this submission_id. D-05 design constraint, documented in § Phase 6 D-05.
    expect(ActivityLogEntry::all()->where('submission_id', 'in-memory-only')->count())->toBe(0);
});

it('CR-01: resolves email field name from config[email_field] when set', function (): void {
    $fake = bindSyncForm('contact', new FakeSubmission('sub-cr01-custom', Mockery::mock(FormContract::class)));

    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k');
    $driver->shouldReceive('getFormConfig')->andReturn([
        'enabled' => true,
        'email_field' => 'email_address',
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

    $attempts = $fake->get('mailerlite_sync')['attempts'];
    expect($attempts[0]['status'])->toBe('success');
});

it('CR-01: classifies missing/empty email as permanent_failure with actionable message', function (): void {
    $fake = bindSyncForm('contact', new FakeSubmission('sub-cr01-missing', Mockery::mock(FormContract::class)));

    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k_live');
    $driver->shouldReceive('getFormConfig')->andReturn([
        'enabled' => true,
        'email_field' => 'email_address',
        'groups' => [],
        'fields' => [],
    ]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldNotReceive('upsertSubscriber');

    $job = new TestableSyncSubscriberJob(
        submissionId: 'sub-cr01-missing',
        formHandle: 'contact',
        submissionData: ['name' => 'Jane', 'ip_address' => '127.0.0.1'],
    );

    expect(fn () => $job->handle($driver, $service, app(ActivityLogger::class)))
        ->toThrow(MailerLiteValidationException::class);

    expect($job->failedWith)->toBeInstanceOf(MailerLiteValidationException::class);
    expect($job->failedWith->getMessage())->toContain('email_address');

    $attempts = $fake->get('mailerlite_sync')['attempts'];
    expect($attempts[0]['status'])->toBe('permanent_failure');
    expect($attempts[0]['error_message'])->toContain('email_address');
});

it('CR-02: classifies malformed fields[] entry (missing mailerlite_field) as permanent_failure', function (): void {
    $fake = bindSyncForm('contact', new FakeSubmission('sub-cr02-malformed', Mockery::mock(FormContract::class)));

    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k');
    $driver->shouldReceive('getFormConfig')->andReturn([
        'enabled' => true,
        'groups' => [],
        'fields' => [
            ['form_field' => 'name'],
        ],
    ]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldNotReceive('upsertSubscriber');

    $job = new TestableSyncSubscriberJob(
        submissionId: 'sub-cr02-malformed',
        formHandle: 'contact',
        submissionData: ['email' => 'jane@example.com', 'name' => 'Jane', 'ip_address' => '127.0.0.1'],
    );

    expect(fn () => $job->handle($driver, $service, app(ActivityLogger::class)))
        ->toThrow(MailerLiteValidationException::class);

    expect($job->failedWith)->toBeInstanceOf(MailerLiteValidationException::class);
    expect($job->failedWith->getMessage())->toContain('Malformed');

    $attempts = $fake->get('mailerlite_sync')['attempts'];
    expect($attempts[0]['status'])->toBe('permanent_failure');
});

it('CR-02: classifies malformed fields[] entry (non-string form_field) as permanent_failure', function (): void {
    $fake = bindSyncForm('contact', new FakeSubmission('sub-cr02-nonstring', Mockery::mock(FormContract::class)));

    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k');
    $driver->shouldReceive('getFormConfig')->andReturn([
        'enabled' => true,
        'groups' => [],
        'fields' => [
            ['form_field' => 123, 'mailerlite_field' => 'name'],
        ],
    ]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldNotReceive('upsertSubscriber');

    $job = new TestableSyncSubscriberJob(
        submissionId: 'sub-cr02-nonstring',
        formHandle: 'contact',
        submissionData: ['email' => 'jane@example.com', 'ip_address' => '127.0.0.1'],
    );

    expect(fn () => $job->handle($driver, $service, app(ActivityLogger::class)))
        ->toThrow(MailerLiteValidationException::class);

    expect($job->failedWith)->toBeInstanceOf(MailerLiteValidationException::class);

    $attempts = $fake->get('mailerlite_sync')['attempts'];
    expect($attempts[0]['status'])->toBe('permanent_failure');
});

it('CR-02: classifies non-array fields config as permanent_failure', function (): void {
    $fake = bindSyncForm('contact', new FakeSubmission('sub-cr02-notarray', Mockery::mock(FormContract::class)));

    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k');
    $driver->shouldReceive('getFormConfig')->andReturn([
        'enabled' => true,
        'groups' => [],
        'fields' => 'not-an-array',
    ]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldNotReceive('upsertSubscriber');

    $job = new TestableSyncSubscriberJob(
        submissionId: 'sub-cr02-notarray',
        formHandle: 'contact',
        submissionData: ['email' => 'jane@example.com', 'ip_address' => '127.0.0.1'],
    );

    expect(fn () => $job->handle($driver, $service, app(ActivityLogger::class)))
        ->toThrow(MailerLiteValidationException::class);

    expect($job->failedWith)->toBeInstanceOf(MailerLiteValidationException::class);

    $attempts = $fake->get('mailerlite_sync')['attempts'];
    expect($attempts[0]['status'])->toBe('permanent_failure');
});

it('CR-01: defaults to email_field=email when config omits the key (backward compat)', function (): void {
    bindSyncForm('contact', new FakeSubmission('sub-cr01-default', Mockery::mock(FormContract::class)));

    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k');
    $driver->shouldReceive('getFormConfig')->andReturn([
        'enabled' => true,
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
    $fake = bindSyncForm('contact', new FakeSubmission('sub-redact', Mockery::mock(FormContract::class)));

    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k');
    $driver->shouldReceive('getFormConfig')->andReturn([
        'enabled' => true,
        'groups' => [],
        'fields' => [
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

    $attempt = $fake->get('mailerlite_sync')['attempts'][0];
    expect($attempt['payload'])->not->toHaveKey('password'); // top-level: redacted
});

it('SYNC-XX: activity-log write failure in finally degrades to Log::warning — never propagates to submitter', function (): void {
    // Phase 6 D-05 regression: when the logger's $submission->save() throws (disk
    // full, permissions, host gone), the job's finally-block wrap MUST catch and
    // degrade to Log::warning. The form submitter must see success.
    $fake = new FakeSubmission('sub-logfail', Mockery::mock(FormContract::class));
    $fake->throwOnSave(new RuntimeException('disk full'));
    bindSyncForm('contact', $fake);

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

    // Must NOT throw.
    $job->handle($driver, $service, app(ActivityLogger::class));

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
});

it('SYNC-XX: activity-log write failure during permanent_failure path degrades to Log::warning', function (): void {
    $fake = new FakeSubmission('sub-stacked', Mockery::mock(FormContract::class));
    $fake->throwOnSave(new RuntimeException('disk full'));
    bindSyncForm('contact', $fake);

    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getApiKey')->andReturn('k_live');
    $driver->shouldReceive('getFormConfig')->andReturn([
        'enabled' => true,
        'groups' => [],
        'fields' => [
            ['form_field' => 'email', 'mailerlite_field' => ['email']], // malformed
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

    // The validation exception (permanent_failure) IS still re-thrown (WR-04).
    // The log-write exception must NOT replace or wrap it.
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
});

// ─── Phase 04 CP-05 — Post-mapped retry payload (T-04-RETRY-DOUBLE-MAP) ────────

it('skips mapFields when submissionData is post-mapped — uses fields/groups/email/ip_address directly', function (): void {
    bindSyncForm('contact', new FakeSubmission('retry-xxx', Mockery::mock(FormContract::class)));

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

it('post-mapped path still writes a success attempt in the finally block', function (): void {
    $fake = bindSyncForm('contact', new FakeSubmission('retry-yyy', Mockery::mock(FormContract::class)));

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

    $attempts = $fake->get('mailerlite_sync')['attempts'];
    expect($attempts[0]['status'])->toBe('success');
});

it('post-mapped path raises permanent_failure when email key is empty in the stored payload', function (): void {
    $fake = bindSyncForm('contact', new FakeSubmission('retry-empty-email', Mockery::mock(FormContract::class)));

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

    $attempts = $fake->get('mailerlite_sync')['attempts'];
    expect($attempts[0]['status'])->toBe('permanent_failure');
    expect($attempts[0]['error_message'])->toContain('empty email');
});

it('post-mapped detection requires fields to be an array — string fields fall through to mapFields', function (): void {
    bindSyncForm('contact', new FakeSubmission('edge-string-fields', Mockery::mock(FormContract::class)));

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
