<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Activity\ActivityLogEntry;
use Concept7\StatamicMailerLite\Tests\Fixtures\FakeSubmission;
use Concept7\StatamicMailerLite\Tests\TestCase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Statamic\Contracts\Forms\Form as FormContract;
use Statamic\Facades\Form;

uses(TestCase::class)->in(
    'Activity',
    'CP',
    'Fieldtypes',
    'Forms',
    'Listeners',
    'MailerLite',
    'Settings',
    'Storage',
    'Sync',
);

if (! function_exists('makeFakeForm')) {
    /**
     * Build a Mockery FormContract mock whose `submissions()` returns the given fakes
     * and whose `submission($id)` resolves the matching fake by id.
     *
     * @param  array<int, FakeSubmission>  $submissions
     */
    function makeFakeForm(string $handle, array $submissions = [], ?string $title = null): Mockery\MockInterface
    {
        $form = Mockery::mock(FormContract::class);
        $form->shouldReceive('handle')->andReturn($handle);
        $form->shouldReceive('title')->andReturn($title ?? ucfirst($handle));
        $form->shouldReceive('store')->andReturn(true);
        $form->shouldReceive('submissions')->andReturn(new Collection($submissions));
        $form->shouldReceive('submission')->andReturnUsing(function ($id) use ($submissions): ?FakeSubmission {
            foreach ($submissions as $fake) {
                if ((string) $fake->id() === (string) $id) {
                    return $fake;
                }
            }

            return null;
        });

        // Back-ref so $submission->form()->handle() works downstream.
        foreach ($submissions as $fake) {
            $fake->form($form);
        }

        return $form;
    }
}

if (! function_exists('bindFormFacade')) {
    /**
     * Wire the Form facade so:
     *   Form::find($handle) → form mock matching that handle (or null)
     *   Form::all()         → Collection of all form mocks
     *
     * Pass keyed by handle, e.g. ['contact' => $form, 'newsletter' => $form2].
     *
     * @param  array<string, Mockery\MockInterface>  $forms
     */
    function bindFormFacade(array $forms): void
    {
        Form::shouldReceive('find')->andReturnUsing(function ($handle) use ($forms): ?Mockery\MockInterface {
            return $forms[(string) $handle] ?? null;
        });

        Form::shouldReceive('all')->andReturn(new Collection(array_values($forms)));
    }
}

if (! function_exists('seedSubmissionWithSync')) {
    /**
     * Build a FakeSubmission carrying a `mailerlite_sync.attempts[]` block shaped
     * exactly as the runtime ActivityLogger would write it. Returns metadata
     * including the read-side ActivityLogEntry DTO for the seeded attempt.
     *
     * Replaces the JSONL-era `seedActivityLogEntry()` helper — see documentation.md
     * § Phase 6 D-05 (submissions-as-source-of-truth).
     *
     * Caller still needs to wire Form::find() / Form::all() via {@see bindFormFacade()}
     * if the test exercises read-side paths.
     *
     * @param  array{
     *     form_handle?: string,
     *     submission_id?: string|null,
     *     status?: string,
     *     payload?: array<string, mixed>,
     *     error_message?: string|null,
     * }  $attrs
     * @return array{
     *     attempt_id: string,
     *     submission_id: string,
     *     form_handle: string,
     *     submission: FakeSubmission,
     *     entry: ActivityLogEntry,
     * }
     */
    function seedSubmissionWithSync(array $attrs = [], ?Carbon $createdAt = null): array
    {
        $formHandle = (string) ($attrs['form_handle'] ?? 'contact');
        $submissionId = (string) (array_key_exists('submission_id', $attrs) && is_string($attrs['submission_id'])
            ? $attrs['submission_id']
            : 'sub-'.Str::uuid()->toString());
        $status = (string) ($attrs['status'] ?? 'success');
        $payload = isset($attrs['payload']) && is_array($attrs['payload']) ? $attrs['payload'] : [];
        $errorMessage = array_key_exists('error_message', $attrs)
            ? (is_string($attrs['error_message']) ? $attrs['error_message'] : null)
            : null;

        $attemptId = (string) Str::uuid();
        $attemptedAt = ($createdAt ?? Carbon::now())->toIso8601String();

        $attempt = [
            'id' => $attemptId,
            'attempted_at' => $attemptedAt,
            'status' => $status,
            'payload' => $payload,
            'error_message' => $errorMessage,
        ];

        $form = Mockery::mock(FormContract::class);
        $form->shouldReceive('handle')->andReturn($formHandle);
        $form->shouldReceive('title')->andReturn(ucfirst($formHandle));

        $submission = new FakeSubmission(
            id: $submissionId,
            form: $form,
            data: ['mailerlite_sync' => ['attempts' => [$attempt]]],
        );

        $entry = ActivityLogEntry::fromAttempt(
            attempt: $attempt,
            formHandle: $formHandle,
            submissionId: $submissionId,
        );

        if ($entry === null) {
            throw new RuntimeException('seedSubmissionWithSync failed to project ActivityLogEntry');
        }

        return [
            'attempt_id' => $attemptId,
            'submission_id' => $submissionId,
            'form_handle' => $formHandle,
            'submission' => $submission,
            'entry' => $entry,
        ];
    }
}
