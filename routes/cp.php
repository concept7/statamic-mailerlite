<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\CP\ActivityController;
use Concept7\StatamicMailerLite\CP\DashboardController;
use Concept7\StatamicMailerLite\CP\RetryController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| MailerLite addon CP routes
|--------------------------------------------------------------------------
| Statamic's AddonServiceProvider::bootRoutes() (vendor:548-556) auto-loads
| this file and wraps it with the /cp/ URL prefix and the CP authentication
| middleware group automatically.
|
| DO NOT re-add those — double-prefixing breaks route resolution.
|
| The permission middleware (D-12 + SET-05) gates all routes. Statamic's
| Gate::after hook (vendor AuthServiceProvider:147-162) grants super-users
| automatic bypass on this Statamic-registered permission.
|
| Settings UI is provided by Statamic's native addon-settings system at
| Tools → Addons (auto-rendered from resources/blueprints/settings.yaml);
| no dedicated /cp/mailerlite/settings route is declared here.
*/

Route::middleware(['can:configure mailerlite'])->group(function (): void {
    // CP-01 + D-13 — top-level dashboard.
    Route::get('mailerlite', [DashboardController::class, 'index'])
        ->name('mailerlite.dashboard');

    // CP-04 — per-form activity log read view.
    Route::get('mailerlite/forms/{form}/activity', [ActivityController::class, 'show'])
        ->name('mailerlite.activity.show');

    // CP-05 — retry endpoint. URL segment is `{log}` not `{entry}` because
    // Statamic's RouteServiceProvider::bindEntries() (vendor:80-100) registers
    // a global `Routes::bind('entry', ...)` that resolves to a Statamic Entry
    // model on CP routes — Entry::find($uuid) returns null for our activity-log
    // UUID, raising NotFoundHttpException before the controller ever runs.
    Route::post('mailerlite/forms/{form}/activity/{log}/retry', [RetryController::class, 'store'])
        ->middleware('throttle:mailerlite-retry')
        ->name('mailerlite.activity.retry');
});
