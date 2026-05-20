<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Storage;

use Concept7\StatamicMailerLite\Storage\Exceptions\MailerLiteStorageException;

interface StorageDriverInterface
{
    /**
     * Returns the plaintext API key, or '' on miss / decrypt failure.
     *
     * Lenient read — never throws; '' is a valid sentinel that indicates the
     * key has not been configured yet.
     */
    public function getApiKey(): string;

    /**
     * Persists the API key.
     *
     * Loud-write — any I/O failure escalates to MailerLiteStorageException so
     * the CP surfaces it instead of silently dropping the key.
     *
     * @throws MailerLiteStorageException
     */
    public function saveApiKey(string $key): void;

    /**
     * Returns the per-form config for $handle, or [] on miss (lenient read).
     *
     * @return array{
     *     enabled?: bool,
     *     groups?: array<string>,
     *     fields?: array<int, array{form_field: string, mailerlite_field: string}>
     * }
     */
    public function getFormConfig(string $handle): array;

    /**
     * Persists the per-form config for $handle (loud-write; no driver-side validation).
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
     * Returns ALL per-form configs keyed by form handle, or [] on miss (lenient read).
     *
     * @return array<string, array{
     *     enabled: bool,
     *     groups: array<string>,
     *     fields: array<int, array{form_field: string, mailerlite_field: string}>
     * }>
     */
    public function allFormConfigs(): array;
}
