<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Storage;

use Concept7\StatamicMailerLite\Storage\Exceptions\MailerLiteStorageException;

interface StorageDriverInterface
{
    /**
     * Returns the plaintext API key, or '' on miss / decrypt failure.
     *
     * See documentation.md § Phase 1 D-12 + D-06 (lenient read, graceful decrypt).
     */
    public function getApiKey(): string;

    /**
     * Persists the API key, encrypted at rest.
     *
     * See documentation.md § Phase 1 D-13 (loud-write).
     *
     * @throws MailerLiteStorageException
     */
    public function saveApiKey(string $key): void;

    /**
     * Returns the per-form config for $handle, or [] on miss.
     *
     * See documentation.md § Phase 1 D-12 (lenient read).
     *
     * @return array{
     *     enabled?: bool,
     *     groups?: array<string>,
     *     fields?: array<int, array{form_field: string, mailerlite_field: string}>
     * }
     */
    public function getFormConfig(string $handle): array;

    /**
     * Persists the per-form config for $handle.
     *
     * See documentation.md § Phase 1 D-13 + D-14 (loud-write, no driver-side validation).
     *
     * @param array{
     *     enabled: bool,
     *     groups: array<string>,
     *     fields: array<int, array{form_field: string, mailerlite_field: string}>
     * } $data
     *
     * @throws MailerLiteStorageException
     */
    public function saveFormConfig(string $handle, array $data): void;

    /**
     * Returns ALL per-form configs keyed by form handle, or [] on miss.
     *
     * See documentation.md § Phase 1 D-12 (lenient read).
     *
     * @return array<string, array{
     *     enabled: bool,
     *     groups: array<string>,
     *     fields: array<int, array{form_field: string, mailerlite_field: string}>
     * }>
     */
    public function allFormConfigs(): array;
}
