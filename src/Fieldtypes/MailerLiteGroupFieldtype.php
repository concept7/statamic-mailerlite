<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Fieldtypes;

use Concept7\StatamicMailerLite\MailerLite\Contracts\MailerLiteServiceInterface;
use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteHttpException;
use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteValidationException;
use Concept7\StatamicMailerLite\Storage\StorageDriverInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Statamic\Fieldtypes\Relationship;

/**
 * Live-fetch groups multi-select fieldtype with graceful degradation. No synthetic baseline.
 *
 * Item shape uses `title` (mapped from SDK's `name`) for Statamic Relationship consistency.
 * Per-request cache keyed by sha256(api_key) prevents the prior tenant's groups
 * from leaking into a CP request that switches contexts mid-flight.
 */
final class MailerLiteGroupFieldtype extends Relationship
{
    /** @var string */
    protected static $handle = 'mailerlite_group';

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

    public function getIndexItems($request): Collection
    {
        return collect($this->fetchGroups())->values();
    }

    /**
     * @return array{id: string, title: string}
     */
    protected function toItemArray($id): array
    {
        foreach ($this->fetchGroups() as $item) {
            if ($item['id'] === (string) $id) {
                return $item;
            }
        }

        return ['id' => (string) $id, 'title' => (string) $id];
    }

    /**
     * @return array<int, array{id: string, title: string}>
     */
    private function fetchGroups(): array
    {
        $apiKey = app(StorageDriverInterface::class)->getApiKey();

        if ($apiKey === '') {
            return [];
        }

        $cacheKey = hash('sha256', $apiKey);
        if (isset(self::$cache[$cacheKey])) {
            return self::$cache[$cacheKey];
        }

        try {
            $rawItems = app(MailerLiteServiceInterface::class)->listGroups($apiKey);

            // SDK returns {id, name}; Statamic Relationship convention is {id, title}.
            $items = [];
            foreach ($rawItems as $row) {
                $items[] = ['id' => $row['id'], 'title' => $row['name']];
            }

            return self::$cache[$cacheKey] = $items;
        } catch (MailerLiteValidationException|MailerLiteHttpException $e) {
            Log::warning('MailerLite fieldtype fetch failed', [
                'fieldtype' => self::class,
                'message' => $e->getMessage(),
            ]);

            return [];
        }
    }
}
