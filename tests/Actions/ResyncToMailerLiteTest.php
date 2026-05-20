<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Actions\ResyncToMailerLite;
use Concept7\StatamicMailerLite\Sync\SyncSubscriberJob;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Statamic\Contracts\Forms\Form;
use Statamic\Contracts\Forms\Submission;

afterEach(function (): void {
    Mockery::close();
});

function makeActionSubmission(bool $enabled, string $handle = 'contact', string $id = 'sub-action', array $data = []): Submission
{
    $form = Mockery::mock(Form::class);
    $form->shouldReceive('handle')->andReturn($handle);
    $form->shouldReceive('get')->with('enabled')->andReturn($enabled);

    $submission = Mockery::mock(Submission::class);
    $submission->shouldReceive('form')->andReturn($form);
    $submission->shouldReceive('id')->andReturn($id);
    $submission->shouldReceive('data')->andReturn(new Collection($data));

    return $submission;
}

it('is visible on submissions whose form has MailerLite sync enabled', function (): void {
    $action = new ResyncToMailerLite;
    expect($action->visibleTo(makeActionSubmission(true)))->toBeTrue();
});

it('is NOT visible on submissions whose form has MailerLite sync disabled', function (): void {
    $action = new ResyncToMailerLite;
    expect($action->visibleTo(makeActionSubmission(false)))->toBeFalse();
});

it('is NOT visible on non-Submission items', function (): void {
    $action = new ResyncToMailerLite;
    expect($action->visibleTo(new stdClass))->toBeFalse();
});

it('authorize() returns true (any CP user with form access can resync)', function (): void {
    $action = new ResyncToMailerLite;
    expect($action->authorize(null, makeActionSubmission(true)))->toBeTrue();
});

it('run() dispatches a SyncSubscriberJob per selected submission with the data inline', function (): void {
    Bus::fake();

    $items = new Collection([
        makeActionSubmission(true, 'contact', 'sub-1', ['email' => 'a@b.com', 'ip_address' => '1.1.1.1']),
        makeActionSubmission(true, 'contact', 'sub-2', ['email' => 'c@d.com', 'ip_address' => '2.2.2.2']),
    ]);

    (new ResyncToMailerLite)->run($items, []);

    Bus::assertDispatched(SyncSubscriberJob::class, 2);
    Bus::assertDispatched(SyncSubscriberJob::class, function (SyncSubscriberJob $job): bool {
        return $job->submissionId === 'sub-1'
            && $job->formHandle === 'contact'
            && $job->submissionData === ['email' => 'a@b.com', 'ip_address' => '1.1.1.1'];
    });
    Bus::assertDispatched(SyncSubscriberJob::class, function (SyncSubscriberJob $job): bool {
        return $job->submissionId === 'sub-2'
            && $job->submissionData === ['email' => 'c@d.com', 'ip_address' => '2.2.2.2'];
    });
});

it('run() skips non-Submission items silently', function (): void {
    Bus::fake();

    (new ResyncToMailerLite)->run(new Collection([new stdClass]), []);

    Bus::assertNotDispatched(SyncSubscriberJob::class);
});
