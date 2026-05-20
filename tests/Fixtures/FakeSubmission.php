<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Tests\Fixtures;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Statamic\Contracts\Forms\Form as FormContract;
use Statamic\Contracts\Forms\Submission as SubmissionContract;

/**
 * In-memory Submission fake that tracks data() / set() / get() with mutable state.
 *
 * Used by Phase 6 D-05 tests to seed the `mailerlite_sync.attempts[]` annotation
 * without needing a real Stache form on disk. Production code never touches this.
 */
final class FakeSubmission implements SubmissionContract
{
    /** @var array<string, mixed> */
    private array $store = [];

    private bool $saved = false;

    private ?\Throwable $saveError = null;

    public function __construct(
        private string $id,
        private FormContract $form,
        array $data = [],
    ) {
        $this->store = $data;
    }

    public function throwOnSave(\Throwable $exception): self
    {
        $this->saveError = $exception;

        return $this;
    }

    public function id($id = null)
    {
        if ($id !== null) {
            $this->id = (string) $id;
        }

        return $this->id;
    }

    public function form($form = null)
    {
        if ($form !== null) {
            $this->form = $form;
        }

        return $this->form;
    }

    public function fields(): array
    {
        return [];
    }

    public function columns(): array
    {
        return [];
    }

    public function date(): Carbon
    {
        return Carbon::createFromTimestamp((int) (float) $this->id);
    }

    public function data($data = null)
    {
        if ($data !== null) {
            if ($data instanceof Collection) {
                $this->store = $data->all();
            } elseif (is_array($data)) {
                $this->store = $data;
            }
        }

        return new Collection($this->store);
    }

    public function get($field)
    {
        return $this->store[$field] ?? null;
    }

    public function set($field, $value)
    {
        $this->store[$field] = $value;

        return $this;
    }

    public function delete(): bool
    {
        return true;
    }

    public function save(): void
    {
        if ($this->saveError !== null) {
            throw $this->saveError;
        }
        $this->saved = true;
    }

    public function saveWasCalled(): bool
    {
        return $this->saved;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->store;
    }
}
