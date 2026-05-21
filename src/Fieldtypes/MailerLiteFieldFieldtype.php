<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Fieldtypes;

use Concept7\StatamicMailerLite\Support\AddonSettings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use MailerLite\MailerLite;
use Statamic\Fieldtypes\Relationship;
use Throwable;

/**
 * Live-fetch field-mapping fieldtype with synthetic `email` baseline and graceful degradation.
 *
 * The synthetic `email` row is mandatory: CreateSubscriberJob treats
 * `mailerlite_field === 'email'` as the special-case email signal, so the
 * baseline must remain available even when the API key is empty or unreachable.
 *
 * Per-request cache keyed by sha256(api_key) prevents the prior tenant's fields
 * from leaking into a CP request that switches contexts mid-flight.
 */
final class MailerLiteFieldFieldtype extends Relationship
{
    /** @var string */
    protected static $handle = 'mailerlite_field';

    /** @var string */
    protected $component = 'relationship';

    /** @var string */
    protected $indexComponent = 'text';

    /** @var bool */
    protected $canCreate = false;

    /** @var bool */
    protected $canEdit = false;

    /** @var bool */
    protected $canSearch = false;

    /** @var bool */
    protected $statusIcons = false;

    /** @var array<string, array<int, array{id: string, title: string}>> */
    private static array $cache = [];

    /**
     * Flush the per-process cache. Intended for use in test teardown so the
     * static cache does not leak field lists across Pest tests in the same
     * PHP process. Safe to call in production but unnecessary there.
     */
    public static function flushCache(): void
    {
        self::$cache = [];
    }

    public function getIndexItems($request): Collection
    {
        return collect($this->fetchFields())->values();
    }

    /**
     * @param  mixed  $id
     * @return array{id: string, title: string}
     */
    protected function toItemArray($id): array
    {
        if ($id === 'email') {
            return ['id' => 'email', 'title' => __('Email (built-in)')];
        }

        foreach ($this->fetchFields() as $item) {
            if ($item['id'] === (string) $id) {
                return $item;
            }
        }

        return ['id' => (string) $id, 'title' => (string) $id];
    }

    /**
     * @return array<int, array{id: string, title: string}>
     */
    private function fetchFields(): array
    {
        $apiKey = AddonSettings::apiKey();

        if ($apiKey === null) {
            // Empty key or unregistered addon is configuration state, not an error — no warning logged.
            return [$this->emailBaseline()];
        }

        $cacheKey = hash('sha256', $apiKey);

        if (isset(self::$cache[$cacheKey])) {
            return self::$cache[$cacheKey];
        }

        try {
            $mailerLite = new MailerLite(['api_key' => $apiKey]);
            $response = $mailerLite->fields->get(['limit' => 100]);
        } catch (Throwable $exception) {
            Log::warning('MailerLite field fetch failed', [
                'message' => $exception->getMessage(),
            ]);

            // Email baseline persists even on API error.
            return [$this->emailBaseline()];
        }

        $rows = $response['body']['data'] ?? [];

        $items = [];

        foreach ($rows as $row) {
            $items[] = [
                'id' => (string) ($row['id'] ?? ''),
                'title' => (string) ($row['name'] ?? ($row['key'] ?? '')),
            ];
        }

        $result = array_merge([$this->emailBaseline()], $items);

        return self::$cache[$cacheKey] = $result;
    }

    /**
     * @return array{id: string, title: string}
     */
    private function emailBaseline(): array
    {
        return ['id' => 'email', 'title' => __('Email (built-in)')];
    }
}
