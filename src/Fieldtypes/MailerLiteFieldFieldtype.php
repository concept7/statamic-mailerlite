<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Fieldtypes;

use Concept7\StatamicMailerLite\MailerLite\Contracts\MailerLiteServiceInterface;
use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteHttpException;
use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteValidationException;
use Concept7\StatamicMailerLite\Storage\StorageDriverInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Statamic\Fieldtypes\Relationship;

/**
 * Live-fetch field-mapping fieldtype with synthetic `email` baseline and graceful degradation.
 *
 * Per-request cache keyed by sha256(api_key) prevents the prior tenant's fields
 * from leaking into a CP request that switches contexts mid-flight.
 */
final class MailerLiteFieldFieldtype extends Relationship
{
    /** @var string */
    protected static $handle = 'mailerlite_field';

    /** @var bool */
    protected $canCreate = false;

    /** @var bool */
    protected $canEdit = false;

    /** @var bool */
    protected $canSearch = false;

    /** @var bool */
    protected $statusIcons = false;

    /**
     * Per-request cache keyed by sha256(api_key) — survives Statamic's multiple preload() calls
     * and produces a cache miss on tenant switch.
     *
     * @var array<string, array<int, array{id: string, title: string}>>
     */
    private static array $cache = [];

    public function getIndexItems($request): Collection
    {
        return collect($this->fetchFields())->values();
    }

    /**
     * @return array{id: string, title: string}
     */
    protected function toItemArray($id): array
    {
        if ($id === 'email') {
            return ['id' => 'email', 'title' => 'Email (built-in)'];
        }

        foreach ($this->fetchFields() as $item) {
            if ($item['id'] === (string) $id) {
                return $item;
            }
        }

        return ['id' => (string) $id, 'title' => (string) $id];
    }

    /**
     * @return array<int, array{id: string, title: string}>
     */
    private function fetchFields(): array
    {
        $apiKey = app(StorageDriverInterface::class)->getApiKey();

        if ($apiKey === '') {
            // Empty key is configuration state, not error — no warning logged (D-17).
            return [['id' => 'email', 'title' => 'Email (built-in)']];
        }

        $cacheKey = hash('sha256', $apiKey);
        if (isset(self::$cache[$cacheKey])) {
            return self::$cache[$cacheKey];
        }

        try {
            $items = app(MailerLiteServiceInterface::class)->listFields($apiKey);
            $result = array_merge(
                [['id' => 'email', 'title' => 'Email (built-in)']],
                $items,
            );

            return self::$cache[$cacheKey] = $result;
        } catch (MailerLiteValidationException|MailerLiteHttpException $e) {
            Log::warning('MailerLite fieldtype fetch failed', [
                'fieldtype' => self::class,
                'message' => $e->getMessage(),
            ]);

            // FT-05 — email baseline persists even on API error.
            return [['id' => 'email', 'title' => 'Email (built-in)']];
        }
    }
}
