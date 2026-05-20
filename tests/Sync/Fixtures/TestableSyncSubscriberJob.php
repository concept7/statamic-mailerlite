<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Tests\Sync\Fixtures;

use Concept7\StatamicMailerLite\Sync\SyncSubscriberJob;
use Throwable;

/**
 * Test fixture extending SyncSubscriberJob to capture $this->fail() calls
 * without requiring a real queue context. Resolves the Mockery+final
 * incompatibility (checker I-002) — Mockery cannot partial-mock final
 * classes, so SyncSubscriberJob is non-final and this fixture extends it
 * for testability.
 */
class TestableSyncSubscriberJob extends SyncSubscriberJob
{
    public ?Throwable $failedWith = null;

    public function fail($exception = null): void
    {
        $this->failedWith = $exception;
        // Deliberately do NOT call parent::fail() — that requires a real
        // queue context. Pitfall 1 (fail() returns control normally) means
        // the rest of handle() including finally still runs, which is
        // exactly what tests verify.
    }
}
