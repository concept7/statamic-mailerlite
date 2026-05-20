<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Storage\StorageDriverInterface;
use Concept7\StatamicMailerLite\Sync\SyncSubscriberJob;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Statamic\Contracts\Forms\Form;
use Statamic\Contracts\Forms\Submission;
use Statamic\Events\FormSubmitted;
use Statamic\Events\SubmissionCreated;
use Statamic\Facades\Addon;

beforeEach(function (): void {
    // Reset addon settings between tests so prior config (forms array) does
    // not leak across cases. Mirrors AddonYamlDriverTest's beforeEach.
    $addon = Addon::get('concept7/statamic-mailerlite');
    $addon->settings()->set('api_key', null)->set('forms', null)->save();
});

afterEach(function (): void {
    Mockery::close();
});

it('registers a listener for Statamic\\Events\\SubmissionCreated via the service provider', function (): void {
    expect(Event::hasListeners(SubmissionCreated::class))->toBeTrue();
});

it('registers a listener for Statamic\\Events\\FormSubmitted via the service provider', function (): void {
    expect(Event::hasListeners(FormSubmitted::class))->toBeTrue();
});

// WR-07 — assert EXACTLY one listener for each event so a regression that
// re-introduces explicit Event::listen calls on top of Statamic's
// AddonServiceProvider auto-discovery (causing each listener to fire TWICE
// per event — Pitfall documented in StatamicMailerLiteServiceProvider docblock)
// is caught by the integration test, not silently shipped.

it('WR-07: registers EXACTLY one listener for SubmissionCreated (no duplicate auto-discovery)', function (): void {
    /** @var Dispatcher $dispatcher */
    $dispatcher = app('events');
    $listeners = $dispatcher->getListeners(SubmissionCreated::class);

    expect(count($listeners))->toBe(1);
});

it('WR-07: registers EXACTLY one listener for FormSubmitted (no duplicate auto-discovery)', function (): void {
    /** @var Dispatcher $dispatcher */
    $dispatcher = app('events');
    $listeners = $dispatcher->getListeners(FormSubmitted::class);

    expect(count($listeners))->toBe(1);
});

it('dispatches exactly one SyncSubscriberJob when an enabled form fires SubmissionCreated', function (): void {
    Bus::fake();

    // Seed real form config via the Phase 1 driver (the binding Event::listen
    // resolves through). Use the container-resolved driver so the provider's
    // scoped() binding is the path under test.
    $driver = app(StorageDriverInterface::class);
    $driver->saveFormConfig('contact', [
        'enabled' => true,
        'groups' => ['group-1'],
        'fields' => [
            ['form_field' => 'name', 'mailerlite_field' => 'subscriber_name'],
        ],
    ]);

    $form = Mockery::mock(Form::class);
    $form->shouldReceive('handle')->andReturn('contact');
    $form->shouldReceive('store')->andReturn(true);

    $submission = Mockery::mock(Submission::class);
    $submission->shouldReceive('form')->andReturn($form);
    $submission->shouldReceive('id')->andReturn('sub-integration-001');

    // Fire the real event through Laravel's dispatcher — the provider's
    // Event::listen wiring should route to SubmissionCreatedListener.
    event(new SubmissionCreated($submission));

    Bus::assertDispatched(SyncSubscriberJob::class, 1);
    Bus::assertDispatched(SyncSubscriberJob::class, function (SyncSubscriberJob $job): bool {
        return $job->submissionId === 'sub-integration-001'
            && $job->formHandle === 'contact';
    });
});

it('does NOT dispatch a Job when the form has no MailerLite config (success criterion #5)', function (): void {
    Bus::fake();

    // Note: no saveFormConfig call — the form has no config seeded.
    $form = Mockery::mock(Form::class);
    $form->shouldReceive('handle')->andReturn('untouched-form');
    $form->allows('store')->andReturn(true);

    $submission = Mockery::mock(Submission::class);
    $submission->shouldReceive('form')->andReturn($form);
    $submission->allows('id')->andReturn('sub-no-config');

    event(new SubmissionCreated($submission));

    Bus::assertNotDispatched(SyncSubscriberJob::class);
});

it('does NOT dispatch a Job when the form has enabled: false', function (): void {
    Bus::fake();

    $driver = app(StorageDriverInterface::class);
    $driver->saveFormConfig('disabled-form', [
        'enabled' => false,
        'groups' => [],
        'fields' => [],
    ]);

    $form = Mockery::mock(Form::class);
    $form->shouldReceive('handle')->andReturn('disabled-form');
    $form->allows('store')->andReturn(true);

    $submission = Mockery::mock(Submission::class);
    $submission->shouldReceive('form')->andReturn($form);
    $submission->allows('id')->andReturn('sub-disabled-int');

    event(new SubmissionCreated($submission));

    Bus::assertNotDispatched(SyncSubscriberJob::class);
});

it('FormSubmitted listener mutates the submission via set (SYNC-01 end-to-end)', function (): void {
    $submission = Mockery::mock(Submission::class);
    $submission->shouldReceive('set')
        ->with('ip_address', Mockery::any())
        ->once()
        ->andReturnSelf();

    // Fire the real event — FormSubmittedListener should be invoked by the dispatcher.
    event(new FormSubmitted($submission));
});
