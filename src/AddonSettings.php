<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite;

use Statamic\Facades\Addon;

/**
 * Thin reader for the addon's native Statamic settings (resources/addons/<slug>.yaml).
 *
 * Replaces the prior StorageDriverInterface abstraction for the one piece of state
 * the addon actually owns: the MailerLite API key. Per-form config lives on each
 * form's own YAML (via the appended config fields) — not mirrored here.
 */
class AddonSettings
{
    private const ADDON_ID = 'concept7/statamic-mailerlite';

    public function apiKey(): string
    {
        $addon = Addon::get(self::ADDON_ID);

        if ($addon === null) {
            return '';
        }

        // raw() — Statamic\Addons\Settings::get() coerces scalars to strings via
        // Antlers, which is fine for the API key (always a string) but inconsistent
        // with how other code expects typed values; raw() avoids the coercion entirely.
        return (string) ($addon->settings()->raw()['api_key'] ?? '');
    }
}
