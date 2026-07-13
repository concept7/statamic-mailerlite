<?php

namespace Concept7\StatamicMailerLite\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use MailerLite\MailerLite;

class CreateSubscriberJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * @param  array<string, mixed>  $submissionData
     * @param  array<int, array{form_field: string, mailerlite_field: string}>  $fieldMapping
     * @param  array<string>  $subscriberGroups
     */
    public function __construct(
        private array $submissionData,
        private array $fieldMapping,
        private array $subscriberGroups,
        private string $apiKey,
        private ?string $ipAddress = null,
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

        if (filled($this->ipAddress)) {
            $data['ip_address'] = $this->ipAddress;
        }

        if (! empty($fields)) {
            $data['fields'] = $fields;
        }

        if (! empty($this->subscriberGroups)) {
            $data['groups'] = $this->subscriberGroups;
        }

        $mailerLite->subscribers->create($data);
    }
}
