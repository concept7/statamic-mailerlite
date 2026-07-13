<?php

namespace Concept7\StatamicMailerLite\Fieldtypes;

use MailerLite\MailerLite;
use Statamic\CP\Column;
use Statamic\Facades\Addon;
use Statamic\Fieldtypes\Relationship;

class MailerLiteGroups extends Relationship
{
    protected $component = 'relationship';

    protected $indexComponent = 'text';

    /** @var array<string, array<int, array{id: string, title: string}>> */
    private static array $cache = [];

    protected function toItemArray($id)
    {
        return collect($this->groups())->firstWhere('id', $id) ?? $this->invalidItemArray($id);
    }

    public function getIndexItems($request)
    {
        return collect($this->groups());
    }

    protected function getColumns()
    {
        return [
            Column::make('title')->label(__('Name')),
        ];
    }

    public function preProcessIndex($data)
    {
        if (! $data) {
            return [];
        }

        return collect($data)->map(function ($id) {
            $item = $this->toItemArray($id);

            return $item['title'] ?? $id;
        })->join(', ');
    }

    /**
     * The selectable MailerLite groups, memoized per request so resolving
     * selected values does not hit the API once per value.
     *
     * @return array<int, array{id: string, title: string}>
     */
    private function groups(): array
    {
        $apiKey = Addon::get('concept7/statamic-mailerlite')->setting('api_key');

        if (blank($apiKey)) {
            return [];
        }

        $cacheKey = hash('sha256', $apiKey);

        if (isset(self::$cache[$cacheKey])) {
            return self::$cache[$cacheKey];
        }

        return self::$cache[$cacheKey] = rescue(function () use ($apiKey): array {
            $response = (new MailerLite(['api_key' => $apiKey]))
                ->groups
                ->get([
                    'limit' => 100,
                    'sort' => 'name',
                ]);

            return collect($response['body']['data'] ?? [])
                ->map(fn (array $group): array => [
                    'id' => $group['id'],
                    'title' => $group['name'],
                ])
                ->all();
        }, [], report: false);
    }
}
