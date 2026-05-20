<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Activity;

final class PayloadRedactor
{
    /**
     * Strip array entries whose KEYS match secret-shaped patterns (top-level only).
     *
     * See documentation.md § Phase 2 D-18 + § Phase 4 CP-07.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function redact(array $payload): array
    {
        return array_filter(
            $payload,
            // Integer keys (indexed arrays) naturally fail the regex — no match.
            // String keys are tested against the D-18 secret-shape pattern.
            fn (string|int $key): bool => preg_match('/password|token|secret|card|cvv/i', (string) $key) === 0,
            ARRAY_FILTER_USE_KEY,
        );
    }
}
