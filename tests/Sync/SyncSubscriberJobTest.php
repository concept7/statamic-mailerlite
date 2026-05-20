<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\AddonSettings;
use Concept7\StatamicMailerLite\MailerLite\Contracts\MailerLiteServiceInterface;
use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteHttpException;
use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteValidationException;
use Concept7\StatamicMailerLite\Sync\SyncSubscriberJob;
use Concept7\StatamicMailerLite\Tests\Sync\Fixtures\TestableSyncSubscriberJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Statamic\Contracts\Forms\Form as FormContract;
use Statamic\Facades\Form;
use Statamic\Forms\Submission as StatamicSubmission;

beforeEach(function (): void {
    $form = Mockery::mock(FormContract::class);
    $form->shouldReceive('makeSubmission')->andReturnUsing(fn (): StatamicSubmission => new StatamicSubmission);
    $form->shouldReceive('handle')->andReturn('contact');
    $form->shouldReceive('store')->andReturn(true);
    // Default empty mappings/groups; individual tests override.
    $form->shouldReceive('get')->with('mappings')->andReturn([])->byDefault();
    $form->shouldReceive('get')->with('groups')->andReturn([])->byDefault();

    Form::shouldReceive('find')->andReturn($form);
    $this->form = $form;
});

afterEach(function (): void {
    Mockery::close();
});

function mockSettings(string $apiKey): AddonSettings
{
    $settings = Mockery::mock(AddonSettings::class);
    $settings->shouldReceive('apiKey')->andReturn($apiKey);
    app()->instance(AddonSettings::class, $settings);

    return $settings;
}

arch('SyncSubscriberJob implements ShouldQueue')
    ->expect(SyncSubscriberJob::class)
    ->toImplement(ShouldQueue::class);

it('declares constructor with three public readonly parameters in the locked order', function (): void {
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

it('does NOT carry an apiKey constructor parameter — read at handle time, never serialised', function (): void {
    $names = array_map(
        fn (ReflectionParameter $p): string => $p->getName(),
        (new ReflectionClass(SyncSubscriberJob::class))->getConstructor()->getParameters(),
    );

    expect($names)->not->toContain('apiKey');
    expect($names)->not->toContain('mappings');
    expect($names)->not->toContain('config');
});

it('declares retry config — tries=3 and backoff=[60,300,900]', function (): void {
    $job = new SyncSubscriberJob('s-1', 'contact');

    expect($job->tries)->toBe(3);
    expect($job->backoff)->toBe([60, 300, 900]);
});

it('handles success outcome', function (): void {
    $settings = mockSettings('k_live_apikey');
    $this->form->shouldReceive('get')->with('mappings')->andReturn([
        ['form_field' => 'name', 'mailerlite_field' => 'subscriber_name'],
    ]);
    $this->form->shouldReceive('get')->with('groups')->andReturn(['group-1']);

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

    $job->handle($settings, $service);
});

it('classifies validation exception as permanent_failure and does not retry', function (): void {
    $settings = mockSettings('k_live');

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('upsertSubscriber')
        ->once()
        ->andThrow(new MailerLiteValidationException('Email is invalid', 422));

    $job = new TestableSyncSubscriberJob(
        submissionId: 'sub-invalid',
        formHandle: 'contact',
        submissionData: ['email' => 'bogus', 'ip_address' => '127.0.0.1'],
    );

    expect(fn () => $job->handle($settings, $service))
        ->toThrow(MailerLiteValidationException::class, 'Email is invalid');

    expect($job->failedWith)->toBeInstanceOf(MailerLiteValidationException::class);
});

it('classifies http exception as transient_failure and re-throws so Laravel retries', function (): void {
    $settings = mockSettings('k_live');

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('upsertSubscriber')
        ->once()
        ->andThrow(new MailerLiteHttpException('Service unavailable', 503));

    $job = new SyncSubscriberJob(
        submissionId: 'sub-503',
        formHandle: 'contact',
        submissionData: ['email' => 'jane@example.com', 'ip_address' => '127.0.0.1'],
    );

    expect(fn () => $job->handle($settings, $service))
        ->toThrow(MailerLiteHttpException::class);
});

it('short-circuits on empty API key with permanent_failure', function (): void {
    $settings = mockSettings('');

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldNotReceive('upsertSubscriber');

    $job = new TestableSyncSubscriberJob(
        submissionId: 'sub-empty-key',
        formHandle: 'contact',
        submissionData: ['email' => 'a@b.com', 'ip_address' => '127.0.0.1'],
    );

    expect(fn () => $job->handle($settings, $service))
        ->toThrow(MailerLiteValidationException::class, 'API key not configured');

    expect($job->failedWith)->toBeInstanceOf(MailerLiteValidationException::class);
});

it('filters empty-string field values before calling the service', function (): void {
    $settings = mockSettings('k');
    $this->form->shouldReceive('get')->with('mappings')->andReturn([
        ['form_field' => 'name', 'mailerlite_field' => 'subscriber_name'],
        ['form_field' => 'phone', 'mailerlite_field' => 'subscriber_phone'],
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

    $job->handle($settings, $service);
});

it('forwards groups + ip_address to the service', function (): void {
    $settings = mockSettings('k');
    $this->form->shouldReceive('get')->with('groups')->andReturn(['g-1', 'g-2']);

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

    $job->handle($settings, $service);
});

it('translates form_field => mailerlite_field per the form blueprint mapping shape', function (): void {
    $settings = mockSettings('k');
    $this->form->shouldReceive('get')->with('mappings')->andReturn([
        ['form_field' => 'name', 'mailerlite_field' => 'subscriber_name'],
        ['form_field' => 'company', 'mailerlite_field' => 'subscriber_company'],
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
        submissionId: 'sub-map',
        formHandle: 'contact',
        submissionData: ['email' => 'a@b.com', 'name' => 'Jane', 'company' => 'Concept7', 'ip_address' => '127.0.0.1'],
    );

    $job->handle($settings, $service);
});

it('when submissionData is non-null, does not require an on-disk submission (store: false path)', function (): void {
    $settings = mockSettings('k');

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('upsertSubscriber')
        ->once()
        ->andReturn(['status_code' => 200]);

    $job = new SyncSubscriberJob(
        submissionId: 'in-memory-only',
        formHandle: 'contact',
        submissionData: ['email' => 'jane@example.com', 'ip_address' => '127.0.0.1'],
    );

    // Must not throw despite no real submission on disk.
    $job->handle($settings, $service);
});

it('classifies missing/empty email as permanent_failure with actionable message', function (): void {
    $settings = mockSettings('k_live');

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldNotReceive('upsertSubscriber');

    $job = new TestableSyncSubscriberJob(
        submissionId: 'sub-missing-email',
        formHandle: 'contact',
        submissionData: ['name' => 'Jane', 'ip_address' => '127.0.0.1'],
    );

    expect(fn () => $job->handle($settings, $service))
        ->toThrow(MailerLiteValidationException::class);

    expect($job->failedWith->getMessage())->toContain('email');
});

it('classifies malformed mappings[] entry (missing mailerlite_field) as permanent_failure', function (): void {
    $settings = mockSettings('k');
    $this->form->shouldReceive('get')->with('mappings')->andReturn([
        ['form_field' => 'name'], // malformed
    ]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldNotReceive('upsertSubscriber');

    $job = new TestableSyncSubscriberJob(
        submissionId: 'sub-malformed',
        formHandle: 'contact',
        submissionData: ['email' => 'jane@example.com', 'name' => 'Jane', 'ip_address' => '127.0.0.1'],
    );

    expect(fn () => $job->handle($settings, $service))
        ->toThrow(MailerLiteValidationException::class);

    expect($job->failedWith->getMessage())->toContain('Malformed');
});

it('classifies malformed mappings[] entry (non-string form_field) as permanent_failure', function (): void {
    $settings = mockSettings('k');
    $this->form->shouldReceive('get')->with('mappings')->andReturn([
        ['form_field' => 123, 'mailerlite_field' => 'name'],
    ]);

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldNotReceive('upsertSubscriber');

    $job = new TestableSyncSubscriberJob(
        submissionId: 'sub-nonstring',
        formHandle: 'contact',
        submissionData: ['email' => 'jane@example.com', 'ip_address' => '127.0.0.1'],
    );

    expect(fn () => $job->handle($settings, $service))
        ->toThrow(MailerLiteValidationException::class);
});

// ─── Resync-action / post-mapped payload path ────────────────────────────────

it('skips mapFields when submissionData is post-mapped — uses fields/groups/email/ip_address directly', function (): void {
    $settings = mockSettings('k_live');
    // Form mappings/groups should NOT be consulted — the post-mapped payload owns these values.
    $this->form->shouldReceive('get')->with('mappings')->andReturn([
        ['form_field' => 'name', 'mailerlite_field' => 'subscriber_name'],
    ]);
    $this->form->shouldReceive('get')->with('groups')->andReturn(['g_from_form_should_not_be_used']);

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

    $job->handle($settings, $service);
});

it('post-mapped path raises permanent_failure when email key is empty', function (): void {
    $settings = mockSettings('k');

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldNotReceive('upsertSubscriber');

    $job = new TestableSyncSubscriberJob(
        submissionId: 'retry-empty-email',
        formHandle: 'contact',
        submissionData: ['email' => '', 'fields' => [], 'groups' => [], 'ip_address' => null],
    );

    expect(fn () => $job->handle($settings, $service))
        ->toThrow(MailerLiteValidationException::class);

    expect($job->failedWith->getMessage())->toContain('empty email');
});

it('post-mapped detection requires fields to be an array — string fields fall through to mapFields', function (): void {
    $settings = mockSettings('k');

    $service = Mockery::mock(MailerLiteServiceInterface::class);
    $service->shouldReceive('upsertSubscriber')
        ->once()
        ->with('k', 'a@b.com', [], [], '1.2.3.4')
        ->andReturn(['status_code' => 200]);

    $job = new SyncSubscriberJob(
        submissionId: 'edge-string-fields',
        formHandle: 'contact',
        submissionData: ['email' => 'a@b.com', 'fields' => 'not-an-array', 'ip_address' => '1.2.3.4'],
    );

    $job->handle($settings, $service);
});
