<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\MailerLite;

use Closure;
use Concept7\StatamicMailerLite\MailerLite\Contracts\MailerLiteServiceInterface;
use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteHttpException;
use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteValidationException;
use MailerLite\Exceptions\MailerLiteHttpException as SdkHttpException;
use MailerLite\Exceptions\MailerLiteValidationException as SdkValidationException;
use MailerLite\MailerLite as MailerLiteClient;

final class MailerLiteService implements MailerLiteServiceInterface
{
    /**
     * Optional client factory — test seam for mocking the SDK client.
     *
     * @var (Closure(string): object)|null
     */
    private $clientFactory;

    /**
     * @param  (Closure(string): object)|null  $clientFactory  Test seam — null in production.
     */
    public function __construct(?Closure $clientFactory = null)
    {
        $this->clientFactory = $clientFactory;
    }

    /**
     * Map an SDK HTTP exception to the addon-namespace equivalent by status code.
     *
     * 4xx → permanent (validation/auth — no retry); 5xx → transient (Laravel retries).
     * 401 specifically lands on the permanent branch — MailerLite returns 401 (not
     * 422) for invalid bearer tokens, so the job classifies it as a configuration
     * error rather than churning through the backoff schedule.
     */
    private function translateHttpException(SdkHttpException $e): MailerLiteValidationException|MailerLiteHttpException
    {
        $code = $e->getCode();

        if ($code >= 400 && $code < 500) {
            return new MailerLiteValidationException($e->getMessage(), $code, $e);
        }

        return new MailerLiteHttpException($e->getMessage(), $code, $e);
    }

    /**
     * Upsert a subscriber via MailerLite's create() endpoint (create-is-upsert-by-email).
     *
     * Stateless — a fresh SDK client is constructed per call so no instance state
     * survives between requests/jobs (multi-tenant safety even in single-mode v1.0).
     *
     * @param  array<string, mixed>  $fields
     * @param  array<int, string>  $groupIds
     * @return array<string, mixed> SDK 1.x default HttpLayer returns array{status_code, headers, body, response}
     *
     * @throws MailerLiteValidationException When MailerLite returns HTTP 4xx (permanent).
     * @throws MailerLiteHttpException When MailerLite returns HTTP 5xx or is unreachable (transient).
     */
    public function upsertSubscriber(
        string $apiKey,
        string $email,
        array $fields,
        array $groupIds,
        ?string $ipAddress,
    ): array {
        $client = $this->clientFactory !== null
            ? ($this->clientFactory)($apiKey)
            : new MailerLiteClient(['api_key' => $apiKey]);

        $payload = ['email' => $email];

        if ($fields !== []) {
            $payload['fields'] = $fields;
        }
        if ($groupIds !== []) {
            $payload['groups'] = $groupIds;
        }
        if ($ipAddress !== null) {
            $payload['ip_address'] = $ipAddress;
        }

        try {
            return $client->subscribers->create($payload);
        } catch (SdkValidationException $e) {
            throw new MailerLiteValidationException($e->getMessage(), 422, $e);
        } catch (SdkHttpException $e) {
            throw $this->translateHttpException($e);
        }
    }

    /**
     * Verify an API key via MailerLite's cheapest read-only endpoint (`fields->get`).
     *
     * MUST NOT call subscribers->create — that endpoint is upsert and would create
     * real subscribers on every call.
     *
     * @throws MailerLiteValidationException When MailerLite returns HTTP 4xx.
     * @throws MailerLiteHttpException When MailerLite returns 5xx or is unreachable.
     */
    public function ping(string $apiKey): bool
    {
        $client = $this->clientFactory !== null
            ? ($this->clientFactory)($apiKey)
            : new MailerLiteClient(['api_key' => $apiKey]);

        try {
            $client->fields->get([]);

            return true;
        } catch (SdkValidationException $e) {
            throw new MailerLiteValidationException($e->getMessage(), 422, $e);
        } catch (SdkHttpException $e) {
            throw $this->translateHttpException($e);
        }
    }

    /**
     * List MailerLite custom subscriber fields, mapped to {id, title} pairs.
     *
     * MailerLite-faithful — the synthetic `email` baseline is added by the fieldtype, not here.
     *
     * @return array<int, array{id: string, title: string}>
     *
     * @throws MailerLiteValidationException When MailerLite returns HTTP 4xx.
     * @throws MailerLiteHttpException When MailerLite returns 5xx or is unreachable.
     */
    public function listFields(string $apiKey): array
    {
        $client = $this->clientFactory !== null
            ? ($this->clientFactory)($apiKey)
            : new MailerLiteClient(['api_key' => $apiKey]);

        try {
            $response = $client->fields->get([]);
        } catch (SdkValidationException $e) {
            throw new MailerLiteValidationException($e->getMessage(), 422, $e);
        } catch (SdkHttpException $e) {
            throw $this->translateHttpException($e);
        }

        $items = [];
        foreach ($response['body']['data'] ?? [] as $field) {
            if (! is_array($field) || ! isset($field['key']) || ! is_string($field['key'])) {
                continue;
            }
            $title = (isset($field['name']) && is_string($field['name']))
                ? $field['name']
                : $field['key'];
            $items[] = ['id' => $field['key'], 'title' => $title];
        }

        return $items;
    }

    /**
     * List MailerLite groups, mapped to {id, name} pairs.
     *
     * @return array<int, array{id: string, name: string}>
     *
     * @throws MailerLiteValidationException When MailerLite returns HTTP 4xx.
     * @throws MailerLiteHttpException When MailerLite returns 5xx or is unreachable.
     */
    public function listGroups(string $apiKey): array
    {
        $client = $this->clientFactory !== null
            ? ($this->clientFactory)($apiKey)
            : new MailerLiteClient(['api_key' => $apiKey]);

        try {
            $response = $client->groups->get([]);
        } catch (SdkValidationException $e) {
            throw new MailerLiteValidationException($e->getMessage(), 422, $e);
        } catch (SdkHttpException $e) {
            throw $this->translateHttpException($e);
        }

        $items = [];
        foreach ($response['body']['data'] ?? [] as $group) {
            if (! is_array($group)) {
                continue;
            }
            if (! isset($group['id']) || ! is_string($group['id'])) {
                continue;
            }
            if (! isset($group['name']) || ! is_string($group['name'])) {
                continue;
            }
            $items[] = ['id' => $group['id'], 'name' => $group['name']];
        }

        return $items;
    }
}
