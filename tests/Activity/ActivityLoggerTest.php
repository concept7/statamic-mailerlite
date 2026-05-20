<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Activity\ActivityLogEntry;
use Concept7\StatamicMailerLite\Activity\ActivityLogger;
use Concept7\StatamicMailerLite\Activity\PayloadRedactor;
use Concept7\StatamicMailerLite\Tests\Fixtures\FakeSubmission;
use Statamic\Contracts\Forms\Form as FormContract;

afterEach(function (): void {
    Mockery::close();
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

it('exposes log as the only public method with the locked five-parameter signature', function (): void {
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

it('persists a success attempt with all six columns populated and payload as array', function (): void {
    $submission = new FakeSubmission(
        id: 'sub-001',
        form: Mockery::mock(FormContract::class),
    );
    $form = makeFakeForm('contact', [$submission]);
    bindFormFacade(['contact' => $form]);

    app(ActivityLogger::class)->log(
        formHandle: 'contact',
        submissionId: 'sub-001',
        status: 'success',
        payload: ['email' => 'jane@example.com', 'fields' => ['name' => 'Jane']],
        errorMessage: null,
    );

    $sync = $submission->get('mailerlite_sync');
    expect($sync)->toBeArray()->toHaveKey('attempts');
    expect($sync['attempts'])->toHaveCount(1);
    $attempt = $sync['attempts'][0];
    expect($attempt['status'])->toBe('success');
    expect($attempt['payload'])->toBe(['email' => 'jane@example.com', 'fields' => ['name' => 'Jane']]);
    expect($attempt['error_message'])->toBeNull();
    expect($attempt['id'])->toBeString()->not->toBeEmpty();
    expect($attempt['attempted_at'])->toBeString();
    expect($submission->saveWasCalled())->toBeTrue();
});

it('persists a transient_failure attempt with errorMessage', function (): void {
    $submission = new FakeSubmission(id: 'sub-002', form: Mockery::mock(FormContract::class));
    $form = makeFakeForm('newsletter', [$submission]);
    bindFormFacade(['newsletter' => $form]);

    app(ActivityLogger::class)->log(
        formHandle: 'newsletter',
        submissionId: 'sub-002',
        status: 'transient_failure',
        payload: ['email' => 'a@b.com'],
        errorMessage: 'connection timeout',
    );

    $entries = ActivityLogEntry::all();
    $row = $entries->firstWhere('status', 'transient_failure');
    expect($row)->not->toBeNull();
    expect($row->error_message)->toBe('connection timeout');
    expect($row->status)->toBe('transient_failure');
});

it('skips when submissionId is null (warns, no annotation written)', function (): void {
    bindFormFacade(['support' => makeFakeForm('support')]);

    app(ActivityLogger::class)->log(
        formHandle: 'support',
        submissionId: null,
        status: 'permanent_failure',
        payload: [],
        errorMessage: 'API key not configured',
    );

    // No submission, no annotation — the constraint introduced by D-05.
    expect(ActivityLogEntry::all())->toHaveCount(0);
});

it('redacts the payload before persistence', function (): void {
    $submission = new FakeSubmission(id: 'sub-redact', form: Mockery::mock(FormContract::class));
    bindFormFacade(['signup' => makeFakeForm('signup', [$submission])]);

    app(ActivityLogger::class)->log(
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

    $stored = $submission->get('mailerlite_sync')['attempts'][0]['payload'];
    expect($stored)->toBe(['email' => 'jane@example.com', 'name' => 'Jane']);
    expect($stored)->not->toHaveKey('password');
    expect($stored)->not->toHaveKey('token');
});

it('appends new attempts on each call (multi-attempt per submission — D-05 Option B)', function (): void {
    $submission = new FakeSubmission(id: 'sub-1', form: Mockery::mock(FormContract::class));
    bindFormFacade(['a' => makeFakeForm('a', [$submission])]);

    $logger = app(ActivityLogger::class);
    $logger->log('a', 'sub-1', 'transient_failure', [], 'temp');
    $logger->log('a', 'sub-1', 'success', [], null);

    $attempts = $submission->get('mailerlite_sync')['attempts'];
    expect($attempts)->toHaveCount(2);
    expect(array_column($attempts, 'status'))->toContain('transient_failure', 'success');
});

it('skips when form is unknown (warns, no exception)', function (): void {
    bindFormFacade([]); // no forms registered

    // Should not throw; logs a warning and returns.
    expect(fn (): mixed => app(ActivityLogger::class)->log(
        formHandle: 'ghost',
        submissionId: 'sub-x',
        status: 'success',
        payload: [],
        errorMessage: null,
    ))->not->toThrow(Exception::class);
});

it('skips when submission cannot be loaded (form.store:false case — warns, no exception)', function (): void {
    // Form exists but the submission id is not present in its submissions collection.
    bindFormFacade(['live' => makeFakeForm('live', [])]);

    expect(fn (): mixed => app(ActivityLogger::class)->log(
        formHandle: 'live',
        submissionId: 'in-memory-only',
        status: 'success',
        payload: [],
        errorMessage: null,
    ))->not->toThrow(Exception::class);

    // No annotation possible — no submission on disk to attach to.
    expect(ActivityLogEntry::all())->toHaveCount(0);
});
