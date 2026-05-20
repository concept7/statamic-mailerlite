<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Sync;

use Concept7\StatamicMailerLite\AddonSettings;
use Concept7\StatamicMailerLite\MailerLite\Contracts\MailerLiteServiceInterface;
use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteHttpException;
use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteValidationException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Statamic\Contracts\Forms\Submission;
use Statamic\Facades\Form;

/**
 * Queued job that upserts a Statamic form submission into MailerLite.
 *
 * NOT `final` — TestableSyncSubscriberJob fixture extends to override fail()
 * (Mockery cannot partial-mock final classes).
 *
 * Reads the API key from the addon's native settings and the per-form mapping
 * config directly off the form's own YAML (via Form::find($handle)->get(...)).
 * No addon-side form-config repository.
 */
class SyncSubscriberJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [60, 300, 900];

    /**
     * IDs only — never serialise the API key or mappings into the queue payload.
     *
     * $submissionData carries the in-memory data when the form has store:false
     * (the submission won't be on disk); null otherwise (job loads from disk).
     *
     * @param  array<string, mixed>|null  $submissionData
     */
    public function __construct(
        public readonly string $submissionId,
        public readonly string $formHandle,
        public readonly ?array $submissionData = null,
    ) {}

    public function handle(
        AddonSettings $settings,
        MailerLiteServiceInterface $service,
    ): void {
        $apiKey = $settings->apiKey();
        $form = Form::find($this->formHandle);

        $result = null;
        $errorMessage = null;

        try {
            if ($form === null) {
                $exception = new MailerLiteValidationException(
                    "Form not found: {$this->formHandle}",
                    422,
                );
                $result = 'permanent_failure';
                $errorMessage = $exception->getMessage();
                $this->fail($exception);
                throw $exception;
            }

            $submission = $this->loadSubmission($form);

            if ($apiKey === '') {
                $exception = new MailerLiteValidationException('API key not configured', 422);
                $result = 'permanent_failure';
                $errorMessage = $exception->getMessage();
                $this->fail($exception);
                throw $exception;
            }

            if ($this->submissionData !== null && $this->isPostMappedPayload($this->submissionData)) {
                // Resync-action path: $submissionData already carries the upsert payload.
                $emailRaw = $this->submissionData['email'] ?? null;
                $email = is_string($emailRaw) ? $emailRaw : '';

                if ($email === '') {
                    $exception = new MailerLiteValidationException(
                        'Stored payload has empty email — cannot retry',
                        422,
                    );
                    $result = 'permanent_failure';
                    $errorMessage = $exception->getMessage();
                    $this->fail($exception);
                    throw $exception;
                }

                $fieldsRaw = $this->submissionData['fields'] ?? [];
                /** @var array<string, mixed> $filteredFields */
                $filteredFields = is_array($fieldsRaw)
                    ? array_filter($fieldsRaw, fn ($v): bool => $v !== '')
                    : [];

                $groupsRaw = $this->submissionData['groups'] ?? [];
                /** @var list<string> $groups */
                $groups = is_array($groupsRaw)
                    ? array_values(array_filter($groupsRaw, 'is_string'))
                    : [];

                $ipRaw = $this->submissionData['ip_address'] ?? null;
                $ipAddress = is_string($ipRaw) ? $ipRaw : null;

                $service->upsertSubscriber($apiKey, $email, $filteredFields, $groups, $ipAddress);
                $result = 'success';
            } else {
                // Fresh sync path: read mappings + groups directly off the form's own YAML.
                $mappings = $this->mappingsFor($form);
                $groups = $this->groupsFor($form);

                $mappedFields = $this->mapFields($submission, $mappings);
                $filteredFields = array_filter($mappedFields, fn ($v): bool => $v !== '');

                $email = $submission->get('email') ?? '';

                if (! is_string($email) || $email === '') {
                    $exception = new MailerLiteValidationException(
                        "Email field 'email' missing or empty on submission",
                        422,
                    );
                    $result = 'permanent_failure';
                    $errorMessage = $exception->getMessage();
                    $this->fail($exception);
                    throw $exception;
                }

                $ipAddressRaw = $submission->get('ip_address');
                $ipAddress = is_string($ipAddressRaw) ? $ipAddressRaw : null;

                $service->upsertSubscriber($apiKey, $email, $filteredFields, $groups, $ipAddress);
                $result = 'success';
            }
        } catch (MailerLiteValidationException $e) {
            if ($result === null) {
                $result = 'permanent_failure';
                $errorMessage = $e->getMessage();
                $this->fail($e);
            }
            throw $e;
        } catch (MailerLiteHttpException $e) {
            $result = 'transient_failure';
            $errorMessage = $e->getMessage();
            throw $e;
        } finally {
            Log::info('MailerLite sync attempt', [
                'form_handle' => $this->formHandle,
                'submission_id' => $this->submissionId,
                'status' => $result ?? 'transient_failure',
                'error' => $errorMessage,
            ]);
        }
    }

    /**
     * Load the submission from in-memory data (store:false) or from disk (store:true).
     */
    private function loadSubmission(\Statamic\Contracts\Forms\Form $form): Submission
    {
        if ($this->submissionData !== null) {
            $submission = $form->makeSubmission();
            $submission->data($this->submissionData);

            return $submission;
        }

        $submission = $form->submission($this->submissionId);

        if ($submission === null) {
            throw new MailerLiteValidationException(
                "Submission not found: {$this->submissionId}",
                422,
            );
        }

        return $submission;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function mappingsFor(\Statamic\Contracts\Forms\Form $form): array
    {
        // `get()` is provided by the ContainsData trait on the concrete Statamic\Forms\Form;
        // the contract doesn't declare it, so suppress the static-analysis flag.
        // @phpstan-ignore-next-line
        $raw = $form->get('mappings');

        return is_array($raw) ? array_values($raw) : [];
    }

    /**
     * @return list<string>
     */
    private function groupsFor(\Statamic\Contracts\Forms\Form $form): array
    {
        // @phpstan-ignore-next-line
        $raw = $form->get('groups');
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_filter($raw, 'is_string'));
    }

    /**
     * Translate form_field => mailerlite_field per the form-blueprint replicator shape.
     *
     * @param  list<array<string, mixed>>  $mappings
     * @return array<string, mixed>
     *
     * @throws MailerLiteValidationException When a mappings[] entry is malformed.
     */
    private function mapFields(Submission $submission, array $mappings): array
    {
        $mapped = [];

        foreach ($mappings as $i => $mapping) {
            if (
                ! is_array($mapping)
                || ! isset($mapping['form_field'], $mapping['mailerlite_field'])
                || ! is_string($mapping['form_field'])
                || ! is_string($mapping['mailerlite_field'])
            ) {
                throw new MailerLiteValidationException(
                    "Malformed mappings[{$i}] — expected {form_field, mailerlite_field} string pair",
                    422,
                );
            }

            $value = $submission->get($mapping['form_field']) ?? '';
            $mapped[$mapping['mailerlite_field']] = $value;
        }

        return $mapped;
    }

    /**
     * Detect a post-mapped payload (the resync-action path stashes the upsert
     * payload directly into $submissionData — no remapping needed).
     *
     * @param  array<string, mixed>  $payload
     */
    private function isPostMappedPayload(array $payload): bool
    {
        return array_key_exists('email', $payload)
            && array_key_exists('fields', $payload)
            && is_array($payload['fields']);
    }
}
