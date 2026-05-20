<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\CP\Concerns;

use Spatie\Multitenancy\Models\Tenant;
use Spatie\Multitenancy\Multitenancy;

/**
 * Defensive guard for CP controllers in multi-tenant hosts — aborts 403 when Spatie
 * is wired up but no tenant is current. No-op on Mode A.
 *
 * See documentation.md § Phase 5 D-06.
 */
trait EnsuresCurrentTenant
{
    private function ensureCurrentTenant(): void
    {
        if (! app()->bound(Multitenancy::class)) {
            return; // Mode A — guard does not apply
        }

        if (Tenant::current() === null) {
            abort(403, 'No tenant context for this request.');
        }
    }
}
