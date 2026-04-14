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

    protected function toItemArray($id)
    {
        $mailerLite = $this->mailerLite();

        if (! $mailerLite) {
            return $this->invalidItemArray($id);
        }

        $response = $mailerLite->groups->find($id);

        if (! isset($response['body']['data'])) {
            return $this->invalidItemArray($id);
        }

        $group = $response['body']['data'];

        return [
            'id' => $group['id'],
            'title' => $group['name'],
        ];
    }

    public function getIndexItems($request)
    {
        $mailerLite = $this->mailerLite();

        if (! $mailerLite) {
            return collect();
        }

        $response = $mailerLite->groups->get([
            'limit' => 100,
            'sort' => 'name',
        ]);

        if (! isset($response['body']['data'])) {
            return collect();
        }

        return collect($response['body']['data'])->map(fn (array $group) => [
            'id' => $group['id'],
            'title' => $group['name'],
        ]);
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

    private function mailerLite(): ?MailerLite
    {
        $apiKey = Addon::get('concept7/statamic-mailerlite')->setting('api_key');

        if (! $apiKey) {
            return null;
        }

        return new MailerLite(['api_key' => $apiKey]);
    }
}
