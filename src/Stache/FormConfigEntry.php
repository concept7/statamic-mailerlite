<?php

namespace Concept7\StatamicMailerlite\Stache;

use Statamic\Entries\Entry;
use Statamic\Support\Arr;

class FormConfigEntry extends Entry
{
    public function id($id = null)
    {
        return $this->fluentlyGetOrSet('slug')->args(func_get_args());
    }

    public function form(?string $form = null)
    {
        if (func_num_args() === 0) {
            return $this->get('form');
        }

        return $this->set('form', $form);
    }

    public function path(): string
    {
        return $this->initialPath ?? $this->buildPath();
    }

    public function buildPath(): string
    {
        return base_path("content/mailerlite/{$this->id()}.yaml");
    }

    /** @return array{form: string, enabled: bool, subscriber_group: string|null, field_mapping: array<string, string>} */
    public function fileData(): array
    {
        return Arr::removeNullValues([
            'form' => $this->form(),
            'enabled' => $this->enabled() ?: null,
            'subscriber_group' => $this->subscriberGroup(),
            'field_mapping' => $this->fieldMapping() ?: null,
        ]);
    }

    public function enabled(?bool $enabled = null)
    {
        if (func_num_args() === 0) {
            return (bool) $this->get('enabled', false);
        }

        return $this->set('enabled', $enabled);
    }

    public function subscriberGroup(?string $subscriberGroup = null)
    {
        if (func_num_args() === 0) {
            return $this->get('subscriber_group');
        }

        return $this->set('subscriber_group', $subscriberGroup);
    }

    /**
     * @param  array<string, string>|null  $fieldMapping
     * @return array<string, string>|self
     */
    public function fieldMapping(?array $fieldMapping = null)
    {
        if (func_num_args() === 0) {
            return $this->get('field_mapping', []);
        }

        return $this->set('field_mapping', $fieldMapping);
    }

    public function fileExtension(): string
    {
        return 'yaml';
    }
}
