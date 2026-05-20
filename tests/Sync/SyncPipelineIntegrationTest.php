<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Sync\SyncSubscriberJob;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Statamic\Contracts\Forms\Form;
use Statamic\Contracts\Forms\Submission;
use Statamic\Events\FormSubmitted;
use Statamic\Events\SubmissionCreated;

afterEach(function (): void {
    Mockery::close();
});

it('registers a listener for Statamic\\Events\\SubmissionCreated via the service provider', function (): void {
    expect(Event::hasListeners(SubmissionCreated::class))->toBeTrue();
});

it('registers a listener for Statamic\\Events\\FormSubmitted via the service provider', function (): void {
    expect(Event::hasListeners(FormSubmitted::class))->toBeTrue();
});

it('registers EXACTLY one listener for SubmissionCreated (no duplicate auto-discovery)', function (): void {
    /** @var Dispatcher $dispatcher */
    $dispatcher = app('events');
    $listeners = $dispatcher->getListeners(SubmissionCreated::class);

    expect(count($listeners))->toBe(1);
});

it('registers EXACTLY one listener for FormSubmitted (no duplicate auto-discovery)', function (): void {
    /** @var Dispatcher $dispatcher */
    $dispatcher = app('events');
    $listeners = $dispatcher->getListeners(FormSubmitted::class);

    expect(count($listeners))->toBe(1);
});

it('dispatches exactly one SyncSubscriberJob when an enabled form fires SubmissionCreated', function (): void {
    Bus::fake();

    $form = Mockery::mock(Form::class);
    $form->shouldReceive('handle')->andReturn('contact');
    $form->shouldReceive('store')->andReturn(true);
    $form->shouldReceive('get')->with('enabled')->andReturn(true);

    $submission = Mockery::mock(Submission::class);
    $submission->shouldReceive('form')->andReturn($form);
    $submission->shouldReceive('id')->andReturn('sub-integration-001');

    event(new SubmissionCreated($submission));

    Bus::assertDispatched(SyncSubscriberJob::class, 1);
    Bus::assertDispatched(SyncSubscriberJob::class, function (SyncSubscriberJob $job): bool {
        return $job->submissionId === 'sub-integration-001'
            && $job->formHandle === 'contact';
    });
});

it('does NOT dispatch a Job when the form has no MailerLite config (enabled is null/missing)', function (): void {
    Bus::fake();

    $form = Mockery::mock(Form::class);
    $form->shouldReceive('handle')->andReturn('untouched-form');
    $form->allows('store')->andReturn(true);
    $form->shouldReceive('get')->with('enabled')->andReturn(null);

    $submission = Mockery::mock(Submission::class);
    $submission->shouldReceive('form')->andReturn($form);
    $submission->allows('id')->andReturn('sub-no-config');

    event(new SubmissionCreated($submission));

    Bus::assertNotDispatched(SyncSubscriberJob::class);
});

it('does NOT dispatch a Job when the form has enabled: false', function (): void {
    Bus::fake();

    $form = Mockery::mock(Form::class);
    $form->shouldReceive('handle')->andReturn('disabled-form');
    $form->allows('store')->andReturn(true);
    $form->shouldReceive('get')->with('enabled')->andReturn(false);

    $submission = Mockery::mock(Submission::class);
    $submission->shouldReceive('form')->andReturn($form);
    $submission->allows('id')->andReturn('sub-disabled-int');

    event(new SubmissionCreated($submission));

    Bus::assertNotDispatched(SyncSubscriberJob::class);
});

it('FormSubmitted listener mutates the submission via set (end-to-end IP capture)', function (): void {
    $submission = Mockery::mock(Submission::class);
    $submission->shouldReceive('set')
        ->with('ip_address', Mockery::any())
        ->once()
        ->andReturnSelf();

    event(new FormSubmitted($submission));
});
