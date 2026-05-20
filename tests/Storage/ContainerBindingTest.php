<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Storage\AddonYamlDriver;
use Concept7\StatamicMailerLite\Storage\StorageDriverInterface;

it('resolves StorageDriverInterface to AddonYamlDriver on plain Statamic', function () {
    // Covers STOR-01 (Phase 1 slice — yaml driver) + ROADMAP success criterion #4.
    // No manual binding code here — resolution flows through the service provider
    // registered automatically by Statamic\Testing\AddonTestCase via the
    // $addonServiceProvider property declared in tests/TestCase.php (Plan 01).
    $resolved = app(StorageDriverInterface::class);

    expect($resolved)->toBeInstanceOf(AddonYamlDriver::class);
});

it('returns the same instance within a single request', function () {
    // Covers D-10 scoped() semantics (first half of ROADMAP success criterion #5).
    // Two consecutive resolutions in the same test method (== same request lifecycle)
    // MUST return the same object identity. A singleton() binding would also pass
    // this test — the next test (forgetScopedInstances) is what proves it's scoped()
    // and not singleton().
    $first = app(StorageDriverInterface::class);
    $second = app(StorageDriverInterface::class);

    expect($second)->toBe($first);
});

it('returns a fresh instance after forgetScopedInstances', function () {
    // Covers STOR-03 + ROADMAP success criterion #5 (second half) +
    // T-TENANT-LEAK-VIA-SINGLETON mitigation evidence.
    //
    // forgetScopedInstances() is what Laravel's kernel calls between HTTP requests
    // (in Octane) and between queued jobs — simulating a new request/job lifecycle.
    // A singleton() binding would FAIL this test (singleton instances persist
    // across forgetScopedInstances). The fact that this test passes is the
    // automated proof that the binding is scoped(), not singleton().
    $first = app(StorageDriverInterface::class);

    $this->app->forgetScopedInstances();

    $second = app(StorageDriverInterface::class);

    expect($second)->not->toBe($first);
    // Both instances are still AddonYamlDriver — the lifecycle reset doesn't
    // change the resolved class, only the cached instance.
    expect($second)->toBeInstanceOf(AddonYamlDriver::class);
});

it('does not register a Facade for the storage driver', function () {
    // T-FACADE-CACHE-LEAK mitigation — RESEARCH §Pitfall 4 + laravel/framework#43151.
    //
    // A Facade-style accessor (e.g. Concept7\StatamicMailerLite\Facades\Storage)
    // would cache the resolved instance statically on the Facade class, bypassing
    // forgetScopedInstances() and defeating scoped() in queue contexts. The
    // simplest defense is structural: no Facade exists.
    //
    // This test asserts:
    //   1. No class named ...\Facades\Storage exists in the addon namespace.
    //   2. No registered alias in the container resolves to StorageDriverInterface.
    expect(class_exists('Concept7\\StatamicMailerLite\\Facades\\Storage'))->toBeFalse();

    // Inspect the container's alias registry. Laravel's Container keeps a
    // protected $abstractAliases array keyed by abstract — the array of
    // short-name roots a Facade could resolve through. We reflect on it to
    // assert no alias points to StorageDriverInterface — equivalent to the
    // (non-existent) getAliases() helper the plan called for.
    $reflection = new ReflectionClass($this->app);
    $property = $reflection->getProperty('abstractAliases');
    $property->setAccessible(true);
    /** @var array<string, array<int, string>> $abstractAliases */
    $abstractAliases = $property->getValue($this->app);
    $aliases = $abstractAliases[StorageDriverInterface::class] ?? [];
    expect($aliases)->toBe([]);
});
