<?php

namespace Concept7\StatamicMailerLite\Stache;

use Statamic\Facades\Path;
use Statamic\Facades\YAML;
use Statamic\Stache\Stores\BasicStore;
use Statamic\Support\Str;
use Symfony\Component\Finder\SplFileInfo;

class FormConfigStore extends BasicStore
{
    public function key(): string
    {
        return 'mailerlite-form-configs';
    }

    public function getItemFilter(SplFileInfo $file): bool
    {
        $filename = Str::after(Path::tidy($file->getPathName()), $this->directory);

        return substr_count($filename, '/') === 0 && $file->getExtension() === 'yaml';
    }

    public function makeItemFromFile($path, $contents)
    {
        $relative = Str::after($path, $this->directory);
        $id = Str::before($relative, '.yaml');

        $data = YAML::file($path)->parse($contents);

        $entry = (new FormConfigEntry)
            ->id($id)
            ->form($data['form'] ?? null)
            ->enabled($data['enabled'] ?? false)
            ->fieldMapping($data['field_mapping'] ?? [])
            ->initialPath($path);

        if (isset($data['subscriber_groups'])) {
            $entry->subscriberGroups($data['subscriber_groups']);
        }

        return $entry;
    }

    public function getItemKey($item): string
    {
        return $item->id();
    }

    protected function getKeyFromPath($path)
    {
        if ($key = parent::getKeyFromPath($path)) {
            return $key;
        }

        return pathinfo($path, PATHINFO_FILENAME);
    }
}
