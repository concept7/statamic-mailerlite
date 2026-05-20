<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Activity;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Statamic\Contracts\Forms\Submission;
use Statamic\Facades\Form;

/**
 * Read-side DTO over the per-submission `mailerlite_sync.attempts[]` annotation.
 *
 * Storage source-of-truth is the Statamic Submission YAML — see documentation.md
 * § Phase 6 D-05 (submissions-as-source-of-truth). Field shape preserved from the
 * original Eloquent schema (Phase 2 D-16) for read-side back-compat with Phase 4
 * controllers and the retry endpoint.
 *
 * Was an Eloquent model (D-16), then a JSONL POPO (D-04, SUPERSEDED).
 */
final class ActivityLogEntry
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly string $id,
        public readonly string $form_handle,
        public readonly ?string $submission_id,
        public readonly string $status,
        public readonly array $payload,
        public readonly ?string $error_message,
        public readonly Carbon $created_at,
    ) {}

    /**
     * All attempts from a given submission, oldest-first (insertion order).
     *
     * @return Collection<int, self>
     */
    public static function forSubmission(Submission $submission): Collection
    {
        $sync = $submission->get('mailerlite_sync');
        if (! is_array($sync)) {
            return new Collection;
        }

        $attempts = $sync['attempts'] ?? [];
        if (! is_array($attempts)) {
            return new Collection;
        }

        $formHandle = $submission->form()->handle();
        $submissionId = (string) $submission->id();

        return collect($attempts)
            ->map(static fn (mixed $attempt): ?self => self::fromAttempt(
                attempt: $attempt,
                formHandle: $formHandle,
                submissionId: $submissionId,
            ))
            ->filter()
            ->values();
    }

    /**
     * All attempts across all submissions of one form.
     *
     * @return Collection<int, self>
     */
    public static function forForm(string $formHandle): Collection
    {
        $form = Form::find($formHandle);
        if ($form === null) {
            return new Collection;
        }

        /** @var Collection<int, self> $entries */
        $entries = collect($form->submissions())
            ->flatMap(static fn (Submission $submission): Collection => self::forSubmission($submission));

        return $entries->values();
    }

    /**
     * All attempts across all forms. Used by the dashboard health summary.
     *
     * @return Collection<int, self>
     */
    public static function all(): Collection
    {
        /** @var Collection<int, self> $entries */
        $entries = collect(Form::all())
            ->flatMap(static fn ($form): Collection => self::forForm((string) $form->handle()));

        return $entries->values();
    }

    /**
     * Find an attempt by its UUID. Scans the given form if provided, all forms otherwise.
     */
    public static function find(string $id, ?string $formHandle = null): ?self
    {
        $collection = $formHandle !== null
            ? self::forForm($formHandle)
            : self::all();

        return $collection->firstWhere('id', $id);
    }

    /**
     * Project a single attempt array (as stored in `mailerlite_sync.attempts[]`)
     * into a read-side DTO. Returns null on malformed/incomplete attempts.
     */
    public static function fromAttempt(
        mixed $attempt,
        string $formHandle,
        ?string $submissionId,
    ): ?self {
        if (! is_array($attempt)) {
            return null;
        }

        $idRaw = $attempt['id'] ?? null;
        $id = is_string($idRaw) ? $idRaw : '';
        if ($id === '') {
            return null;
        }

        $createdAtRaw = $attempt['attempted_at'] ?? null;
        $createdAt = is_string($createdAtRaw) && $createdAtRaw !== ''
            ? Carbon::parse($createdAtRaw)
            : Carbon::now();

        $payloadRaw = $attempt['payload'] ?? [];
        /** @var array<string, mixed> $payload */
        $payload = is_array($payloadRaw) ? $payloadRaw : [];

        $errorMessageRaw = $attempt['error_message'] ?? null;
        $errorMessage = is_string($errorMessageRaw) ? $errorMessageRaw : null;

        return new self(
            id: $id,
            form_handle: $formHandle,
            submission_id: $submissionId,
            status: (string) ($attempt['status'] ?? ''),
            payload: $payload,
            error_message: $errorMessage,
            created_at: $createdAt,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'form_handle' => $this->form_handle,
            'submission_id' => $this->submission_id,
            'status' => $this->status,
            'payload' => $this->payload,
            'error_message' => $this->error_message,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
