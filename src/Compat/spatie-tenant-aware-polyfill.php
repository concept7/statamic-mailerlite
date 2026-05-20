<?php

declare(strict_types=1);

/*
 * Spatie\Multitenancy\Jobs\TenantAware polyfill — optional-dep guarantee for Mode A hosts.
 *
 * SyncSubscriberJob declares `implements ShouldQueue, TenantAware`; without the real package
 * installed PHP fatals at class-load. The real v4.1.1 interface is an empty instanceof marker,
 * so an empty polyfill is behaviour-equivalent. Loaded eagerly via composer.json autoload.files.
 *
 * String literal used instead of ::class so Pint's fully_qualified_strict_types rule doesn't
 * rewrite it into a `use` import (which would trigger autoload and reproduce the fatal).
 *
 * If Spatie ever adds methods to TenantAware, update this polyfill.
 *
 * See documentation.md § Phase 5 D-11 + § Threats T-DETECTOR-FALSE-POSITIVE-IN-TESTS.
 */

if (! interface_exists('Spatie\\Multitenancy\\Jobs\\TenantAware', false)) {
    eval('namespace Spatie\Multitenancy\Jobs; interface TenantAware {}');
}
