<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Listeners\SubmissionCreatedListener;
use Concept7\StatamicMailerLite\Storage\StorageDriverInterface;
use Concept7\StatamicMailerLite\Sync\SyncSubscriberJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Statamic\Contracts\Forms\Form;
use Statamic\Contracts\Forms\Submission;
use Statamic\Events\SubmissionCreated;

afterEach(function (): void {
    Mockery::close();
});

it('dispatches SyncSubscriberJob when MailerLite is enabled for the form (store: true)', function (): void {
    Bus::fake();

    $form = Mockery::mock(Form::class);
    $form->shouldReceive('handle')->andReturn('contact');
    $form->shouldReceive('store')->andReturn(true);

    $submission = Mockery::mock(Submission::class);
    $submission->shouldReceive('form')->andReturn($form);
    $submission->shouldReceive('id')->andReturn('sub-001');

    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getFormConfig')
        ->with('contact')
        ->andReturn(['enabled' => true, 'groups' => [], 'fields' => []]);

    $listener = new SubmissionCreatedListener($driver);
    $listener->handle(new SubmissionCreated($submission));

    Bus::assertDispatched(SyncSubscriberJob::class, function (SyncSubscriberJob $job): bool {
        return $job->submissionId === 'sub-001'
            && $job->formHandle === 'contact'
            && $job->submissionData === null  // Q1 — store: true means data is null
            && $job->tenantId === null;
    });
});

it('does NOT dispatch when MailerLite is disabled for the form (success criterion #5)', function (): void {
    Bus::fake();

    $form = Mockery::mock(Form::class);
    $form->shouldReceive('handle')->andReturn('contact');
    $form->allows('store')->andReturn(true);

    $submission = Mockery::mock(Submission::class);
    $submission->shouldReceive('form')->andReturn($form);
    $submission->allows('id')->andReturn('sub-disabled');

    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getFormConfig')
        ->with('contact')
        ->andReturn(['enabled' => false, 'groups' => [], 'fields' => []]);

    (new SubmissionCreatedListener($driver))->handle(new SubmissionCreated($submission));

    Bus::assertNotDispatched(SyncSubscriberJob::class);
});

it('does NOT dispatch when no MailerLite config exists for the form (success criterion #5)', function (): void {
    Bus::fake();

    $form = Mockery::mock(Form::class);
    $form->shouldReceive('handle')->andReturn('newsletter');
    $form->allows('store')->andReturn(true);

    $submission = Mockery::mock(Submission::class);
    $submission->shouldReceive('form')->andReturn($form);
    $submission->allows('id')->andReturn('sub-noconfig');

    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getFormConfig')
        ->with('newsletter')
        ->andReturn([]); // empty — no MailerLite config

    (new SubmissionCreatedListener($driver))->handle(new SubmissionCreated($submission));

    Bus::assertNotDispatched(SyncSubscriberJob::class);
});

it('Q1 Option A: passes submissionData array when form has store: false', function (): void {
    Bus::fake();

    $form = Mockery::mock(Form::class);
    $form->shouldReceive('handle')->andReturn('contact');
    $form->shouldReceive('store')->andReturn(false); // store: false

    $submission = Mockery::mock(Submission::class);
    $submission->shouldReceive('form')->andReturn($form);
    $submission->shouldReceive('id')->andReturn('sub-nostore');
    $submission->shouldReceive('data')
        ->andReturn(new Collection(['email' => 'jane@example.com', 'name' => 'Jane', 'ip_address' => '127.0.0.1']));

    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getFormConfig')
        ->with('contact')
        ->andReturn(['enabled' => true, 'groups' => [], 'fields' => []]);

    (new SubmissionCreatedListener($driver))->handle(new SubmissionCreated($submission));

    Bus::assertDispatched(SyncSubscriberJob::class, function (SyncSubscriberJob $job): bool {
        return $job->submissionData === ['email' => 'jane@example.com', 'name' => 'Jane', 'ip_address' => '127.0.0.1']
            && $job->submissionId === 'sub-nostore';
    });
});

it('Q1 Option A: passes submissionData null when form has store: true (Job loads from disk)', function (): void {
    Bus::fake();

    $form = Mockery::mock(Form::class);
    $form->shouldReceive('handle')->andReturn('contact');
    $form->shouldReceive('store')->andReturn(true);

    $submission = Mockery::mock(Submission::class);
    $submission->shouldReceive('form')->andReturn($form);
    $submission->shouldReceive('id')->andReturn('sub-stored');
    $submission->shouldNotReceive('data'); // store: true — data not read in listener

    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getFormConfig')->andReturn(['enabled' => true]);

    (new SubmissionCreatedListener($driver))->handle(new SubmissionCreated($submission));

    Bus::assertDispatched(SyncSubscriberJob::class, function (SyncSubscriberJob $job): bool {
        return $job->submissionData === null;
    });
});

it('does NOT implement ShouldQueue (only the Job is queued)', function (): void {
    $reflection = new ReflectionClass(SubmissionCreatedListener::class);
    expect($reflection->isFinal())->toBeTrue();
    expect($reflection->implementsInterface(ShouldQueue::class))->toBeFalse();
});

it('takes exactly one constructor parameter — private readonly StorageDriverInterface', function (): void {
    $reflection = new ReflectionClass(SubmissionCreatedListener::class);
    $constructor = $reflection->getConstructor();
    expect($constructor)->not->toBeNull();
    $params = $constructor->getParameters();

    expect($params)->toHaveCount(1);
    expect($params[0]->getName())->toBe('driver');
    expect((string) $params[0]->getType())->toBe(StorageDriverInterface::class);

    $property = $reflection->getProperty('driver');
    expect($property->isReadOnly())->toBeTrue();
    expect($property->isPrivate())->toBeTrue();
});

it('handle() takes a single SubmissionCreated parameter and returns void', function (): void {
    $method = new ReflectionMethod(SubmissionCreatedListener::class, 'handle');
    $params = $method->getParameters();
    expect($params)->toHaveCount(1);
    expect((string) $params[0]->getType())->toBe(SubmissionCreated::class);
    expect((string) $method->getReturnType())->toBe('void');
});

it('WR-06: accepts truthy-but-not-strict-true enabled values (YAML deserialization edge cases)', function (): void {
    // Previously this test asserted strict bool-true rejection ("strict comparison
    // per D-04"). WR-06 relaxes the check to PHP truthy semantics so common YAML
    // deserialization shapes (1, "yes", "true", "1") work. The "should-be-enabled
    // but invisible" failure mode is the worst kind — silent no-op with no
    // activity log row.
    Bus::fake();

    $form = Mockery::mock(Form::class);
    $form->shouldReceive('handle')->andReturn('contact');
    $form->shouldReceive('store')->andReturn(true);

    $submission = Mockery::mock(Submission::class);
    $submission->shouldReceive('form')->andReturn($form);
    $submission->shouldReceive('id')->andReturn('sub-truthy');

    $driver = Mockery::mock(StorageDriverInterface::class);
    $driver->shouldReceive('getFormConfig')
        ->andReturn(['enabled' => 1]); // truthy int — should NOW dispatch

    (new SubmissionCreatedListener($driver))->handle(new SubmissionCreated($submission));

    Bus::assertDispatched(SyncSubscriberJob::class);
});

it('WR-06: still rejects falsy enabled values (false, 0, "", null, missing)', function (): void {
    Bus::fake();

    $driver = Mockery::mock(StorageDriverInterface::class);

    // Falsy values must still bail out — D-04's "do not sync if config is
    // uncertain" semantics survive: only the strict-bool requirement is
    // relaxed; falsy still means "don't sync".
    foreach ([false, 0, '', null] as $i => $falsyValue) {
        $form = Mockery::mock(Form::class);
        $form->shouldReceive('handle')->andReturn("falsy-form-{$i}");
        $form->allows('store')->andReturn(true);

        $submission = Mockery::mock(Submission::class);
        $submission->shouldReceive('form')->andReturn($form);
        $submission->allows('id')->andReturn("sub-falsy-{$i}");

        $driver->shouldReceive('getFormConfig')
            ->with("falsy-form-{$i}")
            ->andReturn(['enabled' => $falsyValue]);

        (new SubmissionCreatedListener($driver))->handle(new SubmissionCreated($submission));
    }

    Bus::assertNotDispatched(SyncSubscriberJob::class);
});
