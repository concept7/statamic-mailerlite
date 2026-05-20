<?php

declare(strict_types=1);

use Statamic\Facades\Permission;

it('registers the configure mailerlite permission after Statamic boots', function (): void {
    // Permission::all() iterates via Permission::boot()->flattened()
    $hasPermission = Permission::all()->contains(function ($permission): bool {
        return $permission->value() === 'configure mailerlite';
    });

    expect($hasPermission)->toBeTrue();
});

it('groups the permission under the mailerlite label', function (): void {
    // Permission::tree() returns a collection of arrays, each with 'handle', 'label',
    // and 'permissions' keys (vendor Auth/Permissions.php:93-115). The plan referenced
    // $group->value() but Permission::tree() returns plain arrays, not Permission objects.
    // Rule 1 deviation: use array access on 'handle' instead.
    $groups = Permission::tree();
    $hasGroup = collect($groups)->contains(function ($group): bool {
        return ($group['handle'] ?? null) === 'mailerlite';
    });

    expect($hasGroup)->toBeTrue();
});
