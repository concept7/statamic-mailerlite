<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Storage;

use Concept7\StatamicMailerLite\Storage\Exceptions\MailerLiteStorageException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Statamic\Contracts\Addons\Settings;
use Statamic\Facades\Addon;
use Throwable;

final class AddonYamlDriver implements StorageDriverInterface
{
    private const ADDON_ID = 'concept7/statamic-mailerlite';

    /** Lazily resolved Settings instance — one per scoped() lifecycle. */
    private ?Settings $settings = null;

    public function getApiKey(): string
    {
        $settings = $this->settings();

        if ($settings === null) {
            // See documentation.md § Phase 1 D-12 (lenient read on missing manifest).
            return '';
        }

        // Read via raw() — Statamic\Addons\Settings::get() routes values through
        // (string) Antlers::parse(...) which coerces all scalars to strings (e.g.
        // booleans become '1'/''), losing the typed-shape contract on D-02 form configs.
        $cipher = (string) ($settings->raw()['api_key'] ?? '');

        if ($cipher === '') {
            return '';
        }

        try {
            return Crypt::decryptString($cipher);
        } catch (DecryptException) {
            // Mitigates T-DECRYPT-FAIL-LEAK — see documentation.md § Phase 1 D-06 + § Threats.
            Log::warning('MailerLite: API key could not be decrypted — likely APP_KEY rotation or manual edit');

            return '';
        }
    }

    public function saveApiKey(string $key): void
    {
        $settings = $this->settings();

        if ($settings === null) {
            // See documentation.md § Phase 1 D-13 (loud-write on missing manifest).
            throw new MailerLiteStorageException(
                'MailerLite addon manifest is not loaded; cannot persist API key.',
            );
        }

        try {
            $settings->set('api_key', Crypt::encryptString($key))->save();
        } catch (Throwable $e) {
            throw new MailerLiteStorageException(
                'Failed to persist MailerLite API key: '.$e->getMessage(),
                previous: $e,
            );
        }
    }

    public function getFormConfig(string $handle): array
    {
        $settings = $this->settings();

        if ($settings === null) {
            return [];
        }

        $forms = (array) ($settings->raw()['forms'] ?? []);

        return (array) ($forms[$handle] ?? []);
    }

    public function saveFormConfig(string $handle, array $data): void
    {
        $settings = $this->settings();

        if ($settings === null) {
            // See documentation.md § Phase 1 D-13 (loud-write on missing manifest).
            throw new MailerLiteStorageException(
                "MailerLite addon manifest is not loaded; cannot persist config for form [{$handle}].",
            );
        }

        try {
            $forms = (array) ($settings->raw()['forms'] ?? []);
            $forms[$handle] = $data;
            $settings->set('forms', $forms)->save();
        } catch (Throwable $e) {
            throw new MailerLiteStorageException(
                "Failed to persist MailerLite config for form [{$handle}]: ".$e->getMessage(),
                previous: $e,
            );
        }
    }

    public function allFormConfigs(): array
    {
        $settings = $this->settings();

        if ($settings === null) {
            return [];
        }

        return (array) ($settings->raw()['forms'] ?? []);
    }

    /**
     * Resolve the Settings instance, or null if the addon manifest is not yet registered
     * (CP boot-order edge). See documentation.md § Phase 1 D-12 + D-13.
     */
    private function settings(): ?Settings
    {
        if ($this->settings !== null) {
            return $this->settings;
        }

        $addon = Addon::get(self::ADDON_ID);

        if ($addon === null) {
            return null;
        }

        return $this->settings = $addon->settings();
    }
}
