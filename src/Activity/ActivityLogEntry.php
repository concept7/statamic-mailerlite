<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Activity;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Append-only activity log row backed by a JSONL file.
 *
 * Was an Eloquent model (Phase 2 D-16). v1.0 marketplace drops the DB —
 * see documentation.md § Phase 6 D-04.
 *
 * Field shape preserved from the original Eloquent schema for read-side
 * back-compat with Phase 4 controllers, the retry endpoint, and the prune
 * command. `tenant_id` is intentionally omitted (multi-tenancy dropped per
 * Phase 6 D-01).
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
     * Append-only — appends a single row to the JSONL store.
     *
     * @param  array{
     *     form_handle: string,
     *     submission_id?: string|null,
     *     status: string,
     *     payload?: array<string, mixed>,
     *     error_message?: string|null,
     * }  $attrs
     */
    public static function create(array $attrs): self
    {
        $entry = new self(
            id: (string) Str::uuid(),
            form_handle: (string) $attrs['form_handle'],
            submission_id: isset($attrs['submission_id'])
                ? (string) $attrs['submission_id']
                : null,
            status: (string) $attrs['status'],
            payload: isset($attrs['payload']) && is_array($attrs['payload'])
                ? $attrs['payload']
                : [],
            error_message: isset($attrs['error_message'])
                ? (string) $attrs['error_message']
                : null,
            created_at: Carbon::now(),
        );
        ActivityLogStore::append($entry);

        return $entry;
    }

    /**
     * Return all entries oldest-first (insertion order = chronological order;
     * call ->sortByDesc('created_at') at the call site if you want newest-first).
     *
     * @return Collection<int, ActivityLogEntry>
     */
    public static function all(): Collection
    {
        return ActivityLogStore::all();
    }

    public static function find(string $id): ?self
    {
        return self::all()->firstWhere('id', $id);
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

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $createdAtRaw = $data['created_at'] ?? null;
        $createdAt = is_string($createdAtRaw) && $createdAtRaw !== ''
            ? Carbon::parse($createdAtRaw)
            : Carbon::now();

        return new self(
            id: (string) ($data['id'] ?? Str::uuid()),
            form_handle: (string) ($data['form_handle'] ?? ''),
            submission_id: isset($data['submission_id'])
                ? (string) $data['submission_id']
                : null,
            status: (string) ($data['status'] ?? ''),
            payload: isset($data['payload']) && is_array($data['payload'])
                ? $data['payload']
                : [],
            error_message: isset($data['error_message'])
                ? (string) $data['error_message']
                : null,
            created_at: $createdAt,
        );
    }
}
