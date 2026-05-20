<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Sync;

use Concept7\StatamicMailerLite\Activity\ActivityLogger;
use Concept7\StatamicMailerLite\MailerLite\Contracts\MailerLiteServiceInterface;
use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteHttpException;
use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteValidationException;
use Concept7\StatamicMailerLite\Storage\StorageDriverInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Spatie\Multitenancy\Jobs\TenantAware;
use Statamic\Contracts\Forms\Submission;
use Statamic\Facades\Form;

/**
 * Queued job that upserts a Statamic form submission into MailerLite.
 *
 * NOT `final` — TestableSyncSubscriberJob fixture extends to override fail() (Mockery
 * cannot partial-mock final classes).
 *
 * See documentation.md § Phase 2 D-05..D-09 (queue shape, retry policy) +
 * § Phase 5 D-09 + TEN-03 (TenantAware marker interface).
 */
class SyncSubscriberJob implements ShouldQueue, TenantAware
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
     * $submissionData carries the in-memory data when the form has store:false (the
     * submission won't be on disk); null otherwise (job loads from disk).
     *
     * See documentation.md § Phase 2 D-05 + SYNC-04.
     *
     * @param  array<string, mixed>|null  $submissionData
     */
    public function __construct(
        public readonly string $submissionId,
        public readonly string $formHandle,
        public readonly ?array $submissionData = null,
        public readonly ?string $tenantId = null,
    ) {}

    /**
     * Orchestrate the sync pipeline.
     *
     * Dependencies are method-injected so scoped() driver resolves fresh per job and the
     * API key never enters the queue payload.
     *
     * See documentation.md § Phase 2 D-07 + D-19 + SYNC-09 (resolve-in-handle, finally-block log invariant).
     */
    public function handle(
        StorageDriverInterface $driver,
        MailerLiteServiceInterface $service,
        ActivityLogger $logger,
    ): void {
        $config = $driver->getFormConfig($this->formHandle);
        $apiKey = $driver->getApiKey();

        $result = null;
        $payload = [];
        $errorMessage = null;

        // loadSubmission() is inside try so a missing form/submission still hits finally.
        try {
            $submission = $this->loadSubmission();

            if ($apiKey === '') {
                $result = 'permanent_failure';
                $errorMessage = 'API key not configured';
                $exception = new MailerLiteValidationException('API key not configured', 422);
                $this->fail($exception);

                // WR-04: throw so direct callers see the failure — see documentation.md § Phase 2 WR-04.
                throw $exception;
            }

            if ($this->submissionData !== null && $this->isPostMappedPayload($this->submissionData)) {
                // Phase 4 CP-05 post-mapped retry path — skip mapFields() and use stored payload verbatim.
                $emailRaw = $this->submissionData['email'] ?? null;
                $email = is_string($emailRaw) ? $emailRaw : '';

                if ($email === '') {
                    $result = 'permanent_failure';
                    $errorMessage = 'Stored payload has empty email — cannot retry';
                    $exception = new MailerLiteValidationException($errorMessage, 422);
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

                $payload = [
                    'email' => $email,
                    'fields' => $filteredFields,
                    'groups' => $groups,
                    'ip_address' => $ipAddress,
                ];

                $service->upsertSubscriber($apiKey, $email, $filteredFields, $groups, $ipAddress);

                $result = 'success';
            } else {
                $mappedFields = $this->mapFields($submission, $config);
                $filteredFields = array_filter($mappedFields, fn ($v): bool => $v !== '');

                // CR-01: resolve email field handle from config — see documentation.md § Phase 2 CR-01.
                $emailFieldRaw = $config['email_field'] ?? 'email';
                $emailField = is_string($emailFieldRaw) && $emailFieldRaw !== '' ? $emailFieldRaw : 'email';
                $email = $submission->get($emailField) ?? '';

                if (! is_string($email) || $email === '') {
                    $result = 'permanent_failure';
                    $errorMessage = "Email field '{$emailField}' missing or empty on submission";
                    $exception = new MailerLiteValidationException($errorMessage, 422);
                    $this->fail($exception);

                    // WR-04: throw so direct callers see the failure — see documentation.md § Phase 2 WR-04.
                    throw $exception;
                }

                // Phase 2 WR-05 + Phase 4 WR-06 — narrow groups once + filter by is_string on both paths.
                $groupsRaw = $config['groups'] ?? [];
                /** @var list<string> $groups */
                $groups = is_array($groupsRaw)
                    ? array_values(array_filter($groupsRaw, 'is_string'))
                    : [];
                $ipAddressRaw = $submission->get('ip_address');
                $ipAddress = is_string($ipAddressRaw) ? $ipAddressRaw : null;

                $payload = [
                    'email' => $email,
                    'fields' => $filteredFields,
                    'groups' => $groups,
                    'ip_address' => $ipAddress,
                ];

                $service->upsertSubscriber(
                    $apiKey,
                    $email,
                    $filteredFields,
                    $groups,
                    $ipAddress,
                );

                $result = 'success';
            }
        } catch (MailerLiteValidationException $e) {
            $result = 'permanent_failure';
            $errorMessage = $e->getMessage();
            $this->fail($e); // D-09 — skip retries
            // WR-04: throw so direct callers see the failure — see documentation.md § Phase 2 WR-04.
            throw $e;
        } catch (MailerLiteHttpException $e) {
            $result = 'transient_failure';
            $errorMessage = $e->getMessage();
            throw $e; // D-09 — let Laravel retry per $backoff. finally still writes log.
        } finally {
            // Sole log-write site — finally runs even when a catch arm throws.
            // Wrap so activity-log write failures don't escape to the form submitter.
            try {
                $logger->log(
                    tenantId: $this->tenantId,
                    formHandle: $this->formHandle,
                    submissionId: $this->submissionId,
                    status: $result ?? 'transient_failure',
                    payload: $payload,
                    errorMessage: $errorMessage,
                );
            } catch (\Throwable $logException) {
                Log::warning('MailerLite activity log write failed — submission sync outcome not persisted', [
                    'form_handle' => $this->formHandle,
                    'submission_id' => $this->submissionId,
                    'sync_status' => $result ?? 'transient_failure',
                    'log_error' => $logException->getMessage(),
                ]);
            }
        }
    }

    /**
     * Load the submission from in-memory data (store:false) or from disk (store:true).
     *
     * @throws MailerLiteValidationException When form/submission missing (permanent — no retry).
     */
    private function loadSubmission(): Submission
    {
        $form = Form::find($this->formHandle);

        if ($form === null) {
            throw new MailerLiteValidationException(
                "Form not found: {$this->formHandle}",
                422,
            );
        }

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
     * Translate form_field => mailerlite_field per the Phase 1 D-02 typed shape.
     *
     * See documentation.md § Phase 2 D-15 + CR-02 (mapping + malformed-row defense).
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     *
     * @throws MailerLiteValidationException When a fields[] entry is malformed.
     */
    private function mapFields(Submission $submission, array $config): array
    {
        $mapped = [];
        $fields = $config['fields'] ?? [];

        if (! is_array($fields)) {
            throw new MailerLiteValidationException(
                'Malformed form config — fields must be an array',
                422,
            );
        }

        foreach ($fields as $i => $mapping) {
            if (
                ! is_array($mapping)
                || ! isset($mapping['form_field'], $mapping['mailerlite_field'])
                || ! is_string($mapping['form_field'])
                || ! is_string($mapping['mailerlite_field'])
            ) {
                throw new MailerLiteValidationException(
                    "Malformed fields[{$i}] in form config — expected {form_field, mailerlite_field} string pair",
                    422,
                );
            }

            $value = $submission->get($mapping['form_field']) ?? '';
            $mapped[$mapping['mailerlite_field']] = $value;
        }

        return $mapped;
    }

    /**
     * Detect a post-mapped payload (a previous sync's persisted payload, used by Phase 4 CP-05 retry).
     *
     * Three-clause discriminator: email key, fields key, fields value is an array.
     * A raw submission with a stray 'fields' handle would have a scalar value (fails clause 3).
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
