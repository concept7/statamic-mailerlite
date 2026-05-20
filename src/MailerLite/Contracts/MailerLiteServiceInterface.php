<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\MailerLite\Contracts;

use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteHttpException;
use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteValidationException;

interface MailerLiteServiceInterface
{
    /**
     * Upsert a subscriber via MailerLite's create() endpoint.
     *
     * See documentation.md § Phase 2 D-13 (create() is upsert-by-email).
     *
     * @param  array<string, mixed>  $fields  Filtered, mapped subscriber fields
     * @param  array<int, string>  $groupIds  MailerLite group IDs
     * @return array<string, mixed> SDK 1.x default HttpLayer returns array{status_code, headers, body, response}
     *
     * @throws MailerLiteValidationException When MailerLite returns HTTP 4xx (permanent).
     * @throws MailerLiteHttpException When MailerLite returns 5xx or is unreachable (transient).
     */
    public function upsertSubscriber(
        string $apiKey,
        string $email,
        array $fields,
        array $groupIds,
        ?string $ipAddress,
    ): array;

    /**
     * Verify an API key by hitting the cheapest read-only endpoint.
     *
     * MUST NOT delegate to upsertSubscriber — that endpoint is upsert and would create real
     * subscribers on every CP test click.
     *
     * See documentation.md § Phase 3 SET-03 + D-10.
     *
     * @throws MailerLiteValidationException When the API key is invalid (HTTP 4xx).
     * @throws MailerLiteHttpException When MailerLite is unreachable or returns 5xx.
     */
    public function ping(string $apiKey): bool;

    /**
     * List MailerLite custom subscriber fields, mapped to {id, title} pairs.
     *
     * MailerLite-faithful — synthetic `email` baseline is added by the fieldtype, not here.
     * See documentation.md § Phase 3 FT-01 + D-16.
     *
     * @return array<int, array{id: string, title: string}>
     *
     * @throws MailerLiteValidationException When the API key is invalid (HTTP 4xx).
     * @throws MailerLiteHttpException When MailerLite is unreachable or returns 5xx.
     */
    public function listFields(string $apiKey): array;

    /**
     * List MailerLite groups, mapped to {id, name} pairs.
     *
     * See documentation.md § Phase 3 FT-02.
     *
     * @return array<int, array{id: string, name: string}>
     *
     * @throws MailerLiteValidationException When the API key is invalid (HTTP 4xx).
     * @throws MailerLiteHttpException When MailerLite is unreachable or returns 5xx.
     */
    public function listGroups(string $apiKey): array;
}
