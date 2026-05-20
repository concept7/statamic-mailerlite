<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Listeners\SubmissionCreatedListener;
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

function makeListenerForm(string $handle, mixed $enabled, bool $store = true): Form
{
    $form = Mockery::mock(Form::class);
    $form->shouldReceive('handle')->andReturn($handle);
    $form->shouldReceive('store')->andReturn($store);
    $form->shouldReceive('get')->with('enabled')->andReturn($enabled);

    return $form;
}

it('dispatches SyncSubscriberJob when MailerLite is enabled for the form (store: true)', function (): void {
    Bus::fake();

    $form = makeListenerForm('contact', true, true);
    $submission = Mockery::mock(Submission::class);
    $submission->shouldReceive('form')->andReturn($form);
    $submission->shouldReceive('id')->andReturn('sub-001');

    (new SubmissionCreatedListener)->handle(new SubmissionCreated($submission));

    Bus::assertDispatched(SyncSubscriberJob::class, function (SyncSubscriberJob $job): bool {
        return $job->submissionId === 'sub-001'
            && $job->formHandle === 'contact'
            && $job->submissionData === null;
    });
});

it('does NOT dispatch when MailerLite is disabled for the form', function (): void {
    Bus::fake();

    $form = makeListenerForm('contact', false);
    $submission = Mockery::mock(Submission::class);
    $submission->shouldReceive('form')->andReturn($form);
    $submission->allows('id')->andReturn('sub-disabled');

    (new SubmissionCreatedListener)->handle(new SubmissionCreated($submission));

    Bus::assertNotDispatched(SyncSubscriberJob::class);
});

it('does NOT dispatch when the form has no MailerLite config (enabled is null/missing)', function (): void {
    Bus::fake();

    $form = makeListenerForm('newsletter', null);
    $submission = Mockery::mock(Submission::class);
    $submission->shouldReceive('form')->andReturn($form);
    $submission->allows('id')->andReturn('sub-noconfig');

    (new SubmissionCreatedListener)->handle(new SubmissionCreated($submission));

    Bus::assertNotDispatched(SyncSubscriberJob::class);
});

it('passes submissionData array when form has store: false', function (): void {
    Bus::fake();

    $form = makeListenerForm('contact', true, false); // store: false
    $submission = Mockery::mock(Submission::class);
    $submission->shouldReceive('form')->andReturn($form);
    $submission->shouldReceive('id')->andReturn('sub-nostore');
    $submission->shouldReceive('data')
        ->andReturn(new Collection(['email' => 'jane@example.com', 'name' => 'Jane', 'ip_address' => '127.0.0.1']));

    (new SubmissionCreatedListener)->handle(new SubmissionCreated($submission));

    Bus::assertDispatched(SyncSubscriberJob::class, function (SyncSubscriberJob $job): bool {
        return $job->submissionData === ['email' => 'jane@example.com', 'name' => 'Jane', 'ip_address' => '127.0.0.1']
            && $job->submissionId === 'sub-nostore';
    });
});

it('passes submissionData null when form has store: true (job loads from disk)', function (): void {
    Bus::fake();

    $form = makeListenerForm('contact', true, true);
    $submission = Mockery::mock(Submission::class);
    $submission->shouldReceive('form')->andReturn($form);
    $submission->shouldReceive('id')->andReturn('sub-stored');
    $submission->shouldNotReceive('data');

    (new SubmissionCreatedListener)->handle(new SubmissionCreated($submission));

    Bus::assertDispatched(SyncSubscriberJob::class, function (SyncSubscriberJob $job): bool {
        return $job->submissionData === null;
    });
});

it('does NOT implement ShouldQueue (only the Job is queued)', function (): void {
    $reflection = new ReflectionClass(SubmissionCreatedListener::class);
    expect($reflection->isFinal())->toBeTrue();
    expect($reflection->implementsInterface(ShouldQueue::class))->toBeFalse();
});

it('takes no constructor parameters — addon owns no per-form config repository', function (): void {
    $reflection = new ReflectionClass(SubmissionCreatedListener::class);
    $constructor = $reflection->getConstructor();
    expect($constructor === null || $constructor->getNumberOfParameters() === 0)->toBeTrue();
});

it('handle() takes a single SubmissionCreated parameter and returns void', function (): void {
    $method = new ReflectionMethod(SubmissionCreatedListener::class, 'handle');
    $params = $method->getParameters();
    expect($params)->toHaveCount(1);
    expect((string) $params[0]->getType())->toBe(SubmissionCreated::class);
    expect((string) $method->getReturnType())->toBe('void');
});

it('rejects falsy enabled values (strict bool true required)', function (): void {
    Bus::fake();

    foreach ([false, 0, '', null, 'no', 1] as $i => $falsyOrTruthyValue) {
        $form = makeListenerForm("falsy-form-{$i}", $falsyOrTruthyValue);
        $submission = Mockery::mock(Submission::class);
        $submission->shouldReceive('form')->andReturn($form);
        $submission->allows('id')->andReturn("sub-{$i}");

        (new SubmissionCreatedListener)->handle(new SubmissionCreated($submission));
    }

    // Only `true` would have dispatched; none of the values above are strict true.
    Bus::assertNotDispatched(SyncSubscriberJob::class);
});
