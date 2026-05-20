<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Activity;

final class PayloadRedactor
{
    /**
     * Strip array entries whose KEYS match secret-shaped patterns (top-level only).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function redact(array $payload): array
    {
        return array_filter(
            $payload,
            fn (string|int $key): bool => preg_match('/password|token|secret|card|cvv/i', (string) $key) === 0,
            ARRAY_FILTER_USE_KEY,
        );
    }
}
