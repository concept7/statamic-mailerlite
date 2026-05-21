<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Support;

use Statamic\Facades\Addon;

/**
 * Centralised access to the addon's settings.
 *
 * Hardcodes the addon id `concept7/statamic-mailerlite` in exactly one place so
 * the three call sites (listener + two fieldtypes) cannot drift, and so the
 * `Addon::get(...)` nil-dereference guard lives in one location.
 */
final class AddonSettings
{
    private const ADDON_ID = 'concept7/statamic-mailerlite';

    /**
     * Resolve the MailerLite API key from the addon settings.
     *
     * Returns null when the addon is not registered (e.g. workbench install
     * where `composer dump-autoload` was skipped) or when the key is blank.
     * Numeric YAML-parsed keys are normalised to strings before return so
     * callers never need to re-cast.
     */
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
