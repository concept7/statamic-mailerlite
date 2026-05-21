<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Support;

use Statamic\Facades\Addon;

final class AddonSettings
{
    private const ADDON_ID = 'concept7/statamic-mailerlite';

    /** Returns null when addon is unregistered or the key is blank; numeric YAML values are cast to string. */
    public static function apiKey(): ?string
    {
        $addon = Addon::get(self::ADDON_ID);

        if ($addon === null) {
            return null;
        }

        $apiKey = $addon->setting('api_key');

        if (blank($apiKey)) {
            return null;
        }

        return (string) $apiKey;
    }
}
