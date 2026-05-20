<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\CP\ActivityController;
use Concept7\StatamicMailerLite\CP\DashboardController;
use Concept7\StatamicMailerLite\CP\RetryController;
use Concept7\StatamicMailerLite\Settings\SettingsController;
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
| The permission middleware (D-12 + SET-05) gates ALL three routes.
| Statamic's Gate::after hook (vendor AuthServiceProvider:147-162) grants
| super-users automatic bypass on this Statamic-registered permission.
|
| The rate-limit middleware (D-11 + SET-04) limits the test-connection
| action to 5/min/user — see provider's registerTestConnectionRateLimiter().
*/

Route::middleware(['can:configure mailerlite'])->group(function (): void {
    Route::get('mailerlite/settings', [SettingsController::class, 'edit'])
        ->name('mailerlite.settings.edit');

    Route::patch('mailerlite/settings', [SettingsController::class, 'update'])
        ->name('mailerlite.settings.update');

    Route::post('mailerlite/settings/test-connection', [SettingsController::class, 'testConnection'])
        ->middleware('throttle:mailerlite-test-connection')
        ->name('mailerlite.settings.test-connection');

    // CP-01 + D-13 — top-level dashboard (replaces Phase 03's Tools-section nav target).
    Route::get('mailerlite', [DashboardController::class, 'index'])
        ->name('mailerlite.dashboard');

    // CP-04 — per-form activity log read view.
    Route::get('mailerlite/forms/{form}/activity', [ActivityController::class, 'show'])
        ->name('mailerlite.activity.show');

    // CP-05 — retry endpoint. Controller lands in Plan 04-02; route declared here so the
    // dashboard + activity controllers can reference it via cp_route('mailerlite.activity.retry').
    // The throttle:mailerlite-retry middleware references the limiter registered by the
    // provider's registerRetryRateLimiter() in Task 4 of this plan.
    //
    // Plan 04-02 deviation: the URL segment is `{log}` not `{entry}` because Statamic's
    // RouteServiceProvider::bindEntries() (vendor:80-100) registers a global `Routes::bind('entry', ...)`
    // that resolves the value to a Statamic Entry model on CP routes — Entry::find($uuid)
    // returns null for our activity-log UUID, which raises NotFoundHttpException before
    // the controller ever runs. Renaming the URL segment sidesteps the reserved binding.
    Route::post('mailerlite/forms/{form}/activity/{log}/retry', [RetryController::class, 'store'])
        ->middleware('throttle:mailerlite-retry')
        ->name('mailerlite.activity.retry');
});
