<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Fieldtypes;

use Concept7\StatamicMailerLite\Support\AddonSettings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use MailerLite\MailerLite;
use Statamic\CP\Column;
use Statamic\Fieldtypes\Relationship;
use Throwable;

/**
 * Live-fetch groups multi-select fieldtype with graceful degradation.
 *
 * Item shape uses `title` (mapped from SDK's `name`) for Statamic Relationship consistency.
 * Per-request cache keyed by sha256(api_key) prevents the prior tenant's groups
 * from leaking into a CP request that switches contexts mid-flight.
 */
final class MailerLiteGroupFieldtype extends Relationship
{
    /** @var string */
    protected static $handle = 'mailerlite_group';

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
     * static cache does not leak group lists across Pest tests in the same
     * PHP process. Safe to call in production but unnecessary there.
     */
    public static function flushCache(): void
    {
        self::$cache = [];
    }

    public function getIndexItems($request): Collection
    {
        return collect($this->fetchGroups())->values();
    }

    /**
     * @param  mixed  $id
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
     * @return array<int, Column>
     */
    protected function getColumns(): array
    {
        return [
            Column::make('title')->label(__('Name')),
        ];
    }

    /**
     * @param  mixed  $data
     */
    public function preProcessIndex($data): string
    {
        if (! $data) {
            return '';
        }

        return collect($data)
            ->map(fn (string $id): string => $this->toItemArray($id)['title'])
            ->join(', ');
    }

    /**
     * @return array<int, array{id: string, title: string}>
     */
    private function fetchGroups(): array
    {
        $apiKey = AddonSettings::apiKey();

        if ($apiKey === null) {
            return [];
        }

        $cacheKey = hash('sha256', $apiKey);

        if (isset(self::$cache[$cacheKey])) {
            return self::$cache[$cacheKey];
        }

        try {
            $mailerLite = new MailerLite(['api_key' => $apiKey]);
            $response = $mailerLite->groups->get([
                'limit' => 100,
                'sort' => 'name',
            ]);
        } catch (Throwable $exception) {
            Log::warning('MailerLite group fetch failed', [
                'message' => $exception->getMessage(),
            ]);

            return [];
        }

        $rows = $response['body']['data'] ?? [];

        $items = [];

        foreach ($rows as $row) {
            $items[] = [
                'id' => (string) ($row['id'] ?? ''),
                'title' => (string) ($row['name'] ?? ''),
            ];
        }

        return self::$cache[$cacheKey] = $items;
    }
}
