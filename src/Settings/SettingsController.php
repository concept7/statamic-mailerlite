<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Settings;

use Concept7\StatamicMailerLite\MailerLite\Contracts\MailerLiteServiceInterface;
use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteHttpException;
use Concept7\StatamicMailerLite\MailerLite\Exceptions\MailerLiteValidationException;
use Concept7\StatamicMailerLite\Storage\Exceptions\MailerLiteStorageException;
use Concept7\StatamicMailerLite\Storage\StorageDriverInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Statamic\Http\Controllers\CP\CpController;

/**
 * CP settings page — edit, update, testConnection actions.
 *
 * Route-level `can:configure mailerlite` is the only auth gate (no inline checks).
 * See documentation.md § Phase 3 D-01 + D-09 + D-10 + § Threats T-API-KEY-IN-INERTIA-PROP
 * + T-API-KEY-LEAK-IN-VALIDATION-ERROR.
 */
class SettingsController extends CpController
{
    public function edit(StorageDriverInterface $driver): InertiaResponse
    {
        return Inertia::render('MailerLiteSettings', [
            'hasApiKey' => $driver->getApiKey() !== '',
            'updateUrl' => cp_route('mailerlite.settings.update'),
            'testConnectionUrl' => cp_route('mailerlite.settings.test-connection'),
        ]);
    }

    public function update(Request $request, StorageDriverInterface $driver): JsonResponse
    {
        // Custom messages use :attribute only, never :input — mitigates T-API-KEY-LEAK-IN-VALIDATION-ERROR.
        // 4096 cap leaves headroom for ~1000-char JWT sandbox tokens without accepting absurd payloads.
        $validated = $request->validate(
            [
                'api_key' => ['required', 'string', 'min:32', 'max:4096'],
            ],
            [
                'api_key.required' => __('The API key is required.'),
                'api_key.string' => __('The API key must be a string.'),
                'api_key.min' => __('The API key looks too short — double-check the value.'),
                'api_key.max' => __('The API key looks too long — double-check the value.'),
            ],
        );

        // JSON response (not redirect): XHR re-issues 302 as PATCH per HTTP spec, causing
        // an infinite redirect loop on Inertia/Vue. The Vue handler reloads after the toast.
        try {
            $driver->saveApiKey($validated['api_key']);
        } catch (MailerLiteStorageException) {
            return response()->json([
                'success' => false,
                'message' => __("Couldn't save settings — please try again."),
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => __('Settings saved.'),
        ]);
    }

    public function testConnection(
        Request $request,
        MailerLiteServiceInterface $service,
    ): JsonResponse {
        // Read submitted (unsaved) key, not storage — lets admins test before saving. See § Phase 3 D-10.
        $apiKey = (string) $request->input('api_key', '');

        if ($apiKey === '') {
            // The Vue page's empty-key state is client-side; this is defense-in-depth.
            return response()->json([
                'success' => false,
                'errorType' => 'empty-key',
                'message' => 'Enter an API key first.',
            ]);
        }

        try {
            $service->ping($apiKey);

            return response()->json([
                'success' => true,
                'message' => 'Connection successful.',
            ]);
        } catch (MailerLiteValidationException) {
            return response()->json([
                'success' => false,
                'errorType' => 'validation',
                'message' => 'Invalid API key — double-check the value and try again.',
            ]);
        } catch (MailerLiteHttpException) {
            return response()->json([
                'success' => false,
                'errorType' => 'http',
                'message' => "Couldn't reach MailerLite — please try again in a moment.",
            ]);
        }
    }
}
