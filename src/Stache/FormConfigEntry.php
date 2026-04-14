<?php

namespace Concept7\StatamicMailerLite\Stache;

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

    /** @return array{form: string, enabled: bool, subscriber_groups: array<string>|null, field_mapping: array<string, string>} */
    public function fileData(): array
    {
        return Arr::removeNullValues([
            'form' => $this->form(),
            'enabled' => $this->enabled() ?: null,
            'subscriber_groups' => $this->subscriberGroups() ?: null,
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

    /** @param  array<string>|null  $subscriberGroups */
    public function subscriberGroups(?array $subscriberGroups = null)
    {
        if (func_num_args() === 0) {
            return $this->get('subscriber_groups', []);
        }

        return $this->set('subscriber_groups', $subscriberGroups);
    }

    /**
     * @param  array<int, array{form_field: string, mailerlite_field: string}>|null  $fieldMapping
     * @return array<int, array{form_field: string, mailerlite_field: string}>|self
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
