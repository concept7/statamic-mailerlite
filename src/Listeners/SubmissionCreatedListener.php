<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Listeners;

use Concept7\StatamicMailerLite\Storage\StorageDriverInterface;
use Concept7\StatamicMailerLite\Sync\SyncSubscriberJob;
use Statamic\Events\SubmissionCreated;

final class SubmissionCreatedListener
{
    public function __construct(
        private readonly StorageDriverInterface $driver,
    ) {}

    /**
     * Thin dispatch gate — early-returns on missing/disabled config, then dispatches the job.
     *
     * See documentation.md § Phase 2 D-04 + SYNC-02 + WR-06 (truthy-enabled semantics).
     */
    public function handle(SubmissionCreated $event): void
    {
        $form = $event->submission->form();
        $handle = $form->handle();
        $config = $this->driver->getFormConfig($handle);

        // Truthy check (WR-06) — '1', 'yes', true all enable; falsy/missing disable.
        if (! ($config['enabled'] ?? false)) {
            return;
        }

        // Pass in-memory data when the form does not store — the queued job can't load it from disk.
        $submissionData = $form->store() ? null : $event->submission->data()->all();

        SyncSubscriberJob::dispatch(
            (string) $event->submission->id(),
            $handle,
            $submissionData,
        );
    }
}
