<?php

use Concept7\StatamicMailerLite\Jobs\CreateSubscriberJob;
use Concept7\StatamicMailerLite\Listeners\SubmissionCreatedListener;
use Illuminate\Support\Facades\Queue;
use Statamic\Events\SubmissionCreated;
use Statamic\Facades\Addon;
use Statamic\Facades\Form;

beforeEach(function () {
    Queue::fake();
});

function fakeApiKey(?string $apiKey): void
{
    $addon = Mockery::mock();
    $addon->shouldReceive('setting')->with('api_key')->andReturn($apiKey);

    Addon::shouldReceive('get')->with('concept7/statamic-mailerlite')->andReturn($addon);
}

function submissionEvent(array $formData, array $submissionData = []): SubmissionCreated
{
    $form = Form::make('contact');

    foreach ($formData as $key => $value) {
        $form->set($key, $value);
    }

    $submission = $form->makeSubmission();
    $submission->data($submissionData);

    return new SubmissionCreated($submission);
}

function jobProperty(CreateSubscriberJob $job, string $name): mixed
{
    return (new ReflectionClass($job))->getProperty($name)->getValue($job);
}

it('dispatches a subscriber job from the inline form config', function () {
    fakeApiKey('key-123');

    $event = submissionEvent([
        'mailerlite_enabled' => true,
        'mailerlite_group' => '99',
        'mailerlite_field_mapping' => [
            ['form_field' => 'email', 'mailerlite_field' => 'email'],
            ['form_field' => 'name', 'mailerlite_field' => 'name'],
        ],
    ], [
        'email' => 'jane@example.com',
        'name' => 'Jane',
    ]);

    (new SubmissionCreatedListener)->handle($event);

    Queue::assertPushed(CreateSubscriberJob::class, function (CreateSubscriberJob $job) {
        return jobProperty($job, 'apiKey') === 'key-123'
            && jobProperty($job, 'subscriberGroups') === ['99']
            && jobProperty($job, 'submissionData') === ['email' => 'jane@example.com', 'name' => 'Jane']
            && jobProperty($job, 'fieldMapping') === [
                ['form_field' => 'email', 'mailerlite_field' => 'email'],
                ['form_field' => 'name', 'mailerlite_field' => 'name'],
            ];
    });
});

it('passes the submitter ip address to the job', function () {
    fakeApiKey('key-123');

    request()->server->set('REMOTE_ADDR', '203.0.113.7');

    $event = submissionEvent([
        'mailerlite_enabled' => true,
        'mailerlite_field_mapping' => [['form_field' => 'email', 'mailerlite_field' => 'email']],
    ], ['email' => 'a@b.com']);

    (new SubmissionCreatedListener)->handle($event);

    Queue::assertPushed(
        CreateSubscriberJob::class,
        fn (CreateSubscriberJob $job) => jobProperty($job, 'ipAddress') === '203.0.113.7',
    );
});

it('wraps a single selected group into an array', function () {
    fakeApiKey('key-123');

    $event = submissionEvent([
        'mailerlite_enabled' => true,
        'mailerlite_group' => '42',
        'mailerlite_field_mapping' => [['form_field' => 'email', 'mailerlite_field' => 'email']],
    ], ['email' => 'a@b.com']);

    (new SubmissionCreatedListener)->handle($event);

    Queue::assertPushed(
        CreateSubscriberJob::class,
        fn (CreateSubscriberJob $job) => jobProperty($job, 'subscriberGroups') === ['42'],
    );
});

it('passes multiple selected groups to the job', function () {
    fakeApiKey('key-123');

    $event = submissionEvent([
        'mailerlite_enabled' => true,
        'mailerlite_group' => ['42', '99'],
        'mailerlite_field_mapping' => [['form_field' => 'email', 'mailerlite_field' => 'email']],
    ], ['email' => 'a@b.com']);

    (new SubmissionCreatedListener)->handle($event);

    Queue::assertPushed(
        CreateSubscriberJob::class,
        fn (CreateSubscriberJob $job) => jobProperty($job, 'subscriberGroups') === ['42', '99'],
    );
});

it('dispatches without a group when none is selected', function () {
    fakeApiKey('key-123');

    $event = submissionEvent([
        'mailerlite_enabled' => true,
        'mailerlite_field_mapping' => [['form_field' => 'email', 'mailerlite_field' => 'email']],
    ], ['email' => 'a@b.com']);

    (new SubmissionCreatedListener)->handle($event);

    Queue::assertPushed(
        CreateSubscriberJob::class,
        fn (CreateSubscriberJob $job) => jobProperty($job, 'subscriberGroups') === [],
    );
});

it('does not dispatch when sync is disabled', function () {
    fakeApiKey('key-123');

    $event = submissionEvent([
        'mailerlite_enabled' => false,
        'mailerlite_field_mapping' => [['form_field' => 'email', 'mailerlite_field' => 'email']],
    ], ['email' => 'a@b.com']);

    (new SubmissionCreatedListener)->handle($event);

    Queue::assertNothingPushed();
});

it('does not dispatch when the form has no MailerLite config', function () {
    fakeApiKey('key-123');

    (new SubmissionCreatedListener)->handle(submissionEvent([], ['email' => 'a@b.com']));

    Queue::assertNothingPushed();
});

it('does not dispatch when the api key is missing', function () {
    fakeApiKey(null);

    $event = submissionEvent([
        'mailerlite_enabled' => true,
        'mailerlite_field_mapping' => [['form_field' => 'email', 'mailerlite_field' => 'email']],
    ], ['email' => 'a@b.com']);

    (new SubmissionCreatedListener)->handle($event);

    Queue::assertNothingPushed();
});

it('does not dispatch when the field mapping is empty', function () {
    fakeApiKey('key-123');

    $event = submissionEvent([
        'mailerlite_enabled' => true,
        'mailerlite_field_mapping' => [],
    ], ['email' => 'a@b.com']);

    (new SubmissionCreatedListener)->handle($event);

    Queue::assertNothingPushed();
});
