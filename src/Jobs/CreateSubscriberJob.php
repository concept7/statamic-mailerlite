<?php

namespace Concept7\StatamicMailerlite\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use MailerLite\MailerLite;

class CreateSubscriberJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** @param array<string, mixed> $submissionData */
    /** @param array<int, array{form_field: string, mailerlite_field: string}> $fieldMapping */
    public function __construct(
        private array $submissionData,
        private array $fieldMapping,
        private ?string $subscriberGroup,
        private string $apiKey,
    ) {}

    public function handle(): void
    {
        $mailerLite = new MailerLite(['api_key' => $this->apiKey]);

        $email = null;
        $fields = [];

        foreach ($this->fieldMapping as $mapping) {
            $formField = $mapping['form_field'];
            $mailerLiteField = $mapping['mailerlite_field'];
            $value = $this->submissionData[$formField] ?? null;

            if ($mailerLiteField === 'email') {
                $email = $value;
            } else {
                $fields[$mailerLiteField] = $value;
            }
        }

        if (! $email) {
            return;
        }

        $data = ['email' => $email];

        if (! empty($fields)) {
            $data['fields'] = $fields;
        }

        if ($this->subscriberGroup) {
            $data['groups'] = [$this->subscriberGroup];
        }

        $mailerLite->subscribers->create($data);
    }
}
