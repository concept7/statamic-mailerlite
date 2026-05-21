<?php

use Concept7\StatamicMailerLite\Jobs\CreateSubscriberJob;
use Illuminate\Support\Facades\Queue;
use Statamic\Contracts\Forms\Form as FormContract;
use Statamic\Events\SubmissionCreated;
use Statamic\Facades\Form;
use Statamic\Forms\Submission;

beforeEach(function () {
    Queue::fake();
});

/**
 * Create a Statamic form, set the three MailerLite keys at the top level of
 * the form record, and save. Returns the saved form.
 *
 * @param  array<int, array<string, string>>  $mappings
 * @param  array<int, string>  $groups
 */
function makeMailerLiteForm(
    string $handle,
    ?bool $enabled,
    ?array $mappings,
    ?array $groups = null,
): FormContract {
    $form = Form::make($handle)->title(ucfirst($handle));

    if ($enabled !== null) {
        $form->set('enabled', $enabled);
    }

    if ($mappings !== null) {
        $form->set('mappings', $mappings);
    }

    if ($groups !== null) {
        $form->set('groups', $groups);
    }

    $form->save();

    return Form::find($handle);
}

/**
 * Build a real Submission attached to $form, populate its data, and dispatch
 * the SubmissionCreated event so the listener wired in StatamicMailerLiteServiceProvider
 * receives it through the event bus.
 *
 * @param  array<string, mixed>  $data
 */
function fireSubmissionCreated(FormContract $form, array $data): void
{
    $submission = $form->makeSubmission()->data($data);

    event(new SubmissionCreated($submission));
}

/**
 * Read a private property off a CreateSubscriberJob instance — the job is
 * locked (CONTEXT.md), so we use reflection rather than adding a public
 * accessor to satisfy the test's payload assertions.
 */
function readJobProperty(CreateSubscriberJob $job, string $property): mixed
{
    $reflection = new ReflectionProperty($job, $property);

    return $reflection->getValue($job);
}

it('dispatches CreateSubscriberJob with the mapped payload when enabled + api key + mapping are all set', function () {
    $this->setAddonApiKey('test-key-abc');

    $form = makeMailerLiteForm(
        handle: 'happy_form',
        enabled: true,
        mappings: [
            ['form_field' => 'email', 'mailerlite_field' => 'email', 'type' => 'mapping'],
        ],
        groups: ['group-1'],
    );

    fireSubmissionCreated($form, ['email' => 'visitor@example.com']);

    Queue::assertPushed(CreateSubscriberJob::class, 1);
    Queue::assertPushed(
        CreateSubscriberJob::class,
        fn (CreateSubscriberJob $job) => readJobProperty($job, 'submissionData') === ['email' => 'visitor@example.com']
            && readJobProperty($job, 'fieldMapping')[0]['form_field'] === 'email'
            && readJobProperty($job, 'fieldMapping')[0]['mailerlite_field'] === 'email'
            && readJobProperty($job, 'subscriberGroups') === ['group-1']
            && readJobProperty($job, 'apiKey') === 'test-key-abc',
    );
});

it('does not dispatch when enabled is false', function () {
    $this->setAddonApiKey('test-key-abc');

    $form = makeMailerLiteForm(
        handle: 'disabled_form',
        enabled: false,
        mappings: [['form_field' => 'email', 'mailerlite_field' => 'email']],
    );

    fireSubmissionCreated($form, ['email' => 'visitor@example.com']);

    Queue::assertNotPushed(CreateSubscriberJob::class);
});

it('does not dispatch when the api key is blank', function () {
    $this->setAddonApiKey(null);

    $form = makeMailerLiteForm(
        handle: 'no_key_form',
        enabled: true,
        mappings: [['form_field' => 'email', 'mailerlite_field' => 'email']],
    );

    fireSubmissionCreated($form, ['email' => 'visitor@example.com']);

    Queue::assertNotPushed(CreateSubscriberJob::class);
});

it('does not dispatch when mappings is an empty array', function () {
    $this->setAddonApiKey('test-key-abc');

    $form = makeMailerLiteForm(
        handle: 'empty_mappings_form',
        enabled: true,
        mappings: [],
    );

    fireSubmissionCreated($form, ['email' => 'visitor@example.com']);

    Queue::assertNotPushed(CreateSubscriberJob::class);
});

it('does not dispatch when mappings is missing entirely (form never configured the MailerLite section)', function () {
    $this->setAddonApiKey('test-key-abc');

    $form = makeMailerLiteForm(
        handle: 'unconfigured_form',
        enabled: null,
        mappings: null,
        groups: null,
    );

    fireSubmissionCreated($form, ['email' => 'visitor@example.com']);

    Queue::assertNotPushed(CreateSubscriberJob::class);
});

it('does not dispatch when enabled key is missing (treated as not-true)', function () {
    $this->setAddonApiKey('test-key-abc');

    $form = makeMailerLiteForm(
        handle: 'missing_enabled_form',
        enabled: null,
        mappings: [['form_field' => 'email', 'mailerlite_field' => 'email']],
    );

    fireSubmissionCreated($form, ['email' => 'visitor@example.com']);

    Queue::assertNotPushed(CreateSubscriberJob::class);
});

it('does not dispatch (and does not throw) when the submission has no form attached', function () {
    $this->setAddonApiKey('test-key-abc');

    $submission = new Submission;

    event(new SubmissionCreated($submission));

    Queue::assertNotPushed(CreateSubscriberJob::class);
});

it('dispatches with a digit-only api key (YAML parses as int, must not be rejected)', function () {
    // Writing a YAML key without quotes makes Symfony YAML parse it as an int —
    // a regression test for the old `is_string($apiKey)` guard that silently
    // dropped numeric keys.
    $directory = resource_path('addons');

    if (! is_dir($directory)) {
        mkdir($directory, 0755, true);
    }

    file_put_contents($directory.'/statamic-mailerlite.yaml', "api_key: 123456789\n");

    $form = makeMailerLiteForm(
        handle: 'numeric_key_form',
        enabled: true,
        mappings: [['form_field' => 'email', 'mailerlite_field' => 'email', 'type' => 'mapping']],
    );

    fireSubmissionCreated($form, ['email' => 'visitor@example.com']);

    Queue::assertPushed(CreateSubscriberJob::class, 1);
    Queue::assertPushed(
        CreateSubscriberJob::class,
        fn (CreateSubscriberJob $job) => readJobProperty($job, 'apiKey') === '123456789',
    );
});

it('filters out malformed mapping rows missing form_field or mailerlite_field', function () {
    $this->setAddonApiKey('test-key-abc');

    $form = makeMailerLiteForm(
        handle: 'half_filled_mappings_form',
        enabled: true,
        mappings: [
            ['form_field' => 'email', 'mailerlite_field' => 'email', 'type' => 'mapping'],
            ['form_field' => 'name', 'type' => 'mapping'], // missing mailerlite_field
            ['mailerlite_field' => 'phone', 'type' => 'mapping'], // missing form_field
            ['form_field' => '', 'mailerlite_field' => 'company', 'type' => 'mapping'], // blank form_field
        ],
    );

    fireSubmissionCreated($form, ['email' => 'visitor@example.com', 'name' => 'Visitor']);

    Queue::assertPushed(CreateSubscriberJob::class, 1);
    Queue::assertPushed(
        CreateSubscriberJob::class,
        fn (CreateSubscriberJob $job) => count(readJobProperty($job, 'fieldMapping')) === 1
            && readJobProperty($job, 'fieldMapping')[0]['form_field'] === 'email'
            && readJobProperty($job, 'fieldMapping')[0]['mailerlite_field'] === 'email',
    );
});

it('does not dispatch when all mapping rows are malformed', function () {
    $this->setAddonApiKey('test-key-abc');

    $form = makeMailerLiteForm(
        handle: 'all_malformed_mappings_form',
        enabled: true,
        mappings: [
            ['form_field' => 'email', 'type' => 'mapping'], // missing mailerlite_field
            ['mailerlite_field' => 'phone', 'type' => 'mapping'], // missing form_field
        ],
    );

    fireSubmissionCreated($form, ['email' => 'visitor@example.com']);

    Queue::assertNotPushed(CreateSubscriberJob::class);
});
