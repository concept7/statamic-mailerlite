<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\CP;

use Concept7\StatamicMailerLite\CP\Concerns\EnsuresCurrentTenant;
use Concept7\StatamicMailerLite\Storage\StorageDriverInterface;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Statamic\Facades\Form;
use Statamic\Http\Controllers\CP\CpController;

/**
 * Forms dashboard Inertia view — merges Statamic forms with config + sync health stats.
 *
 * See documentation.md § Phase 4 D-13 + CP-01..CP-03 + CP-06.
 */
class DashboardController extends CpController
{
    use EnsuresCurrentTenant;

    public function index(StorageDriverInterface $driver, FormHealthSummary $summary): InertiaResponse
    {
        $this->ensureCurrentTenant();

        $stats = $summary->allByFormHandle();
        $allConfigs = $driver->allFormConfigs();

        $forms = Form::all()
            ->map(function ($form) use ($allConfigs, $stats): array {
                $handle = $form->handle();
                $config = $allConfigs[$handle] ?? [];
                $row = $stats->get($handle);

                return [
                    'handle' => $handle,
                    'title' => $form->title(),
                    'enabled' => (bool) ($config['enabled'] ?? false),
                    'groups' => array_values($config['groups'] ?? []),
                    'last_sync' => $row !== null ? $row->last_sync : null,
                    'failure_count_24h' => $row !== null ? $row->failure_count_24h : 0,
                    'activity_url' => cp_route('mailerlite.activity.show', ['form' => $handle]),
                    // Use route() not cp_route() — cp_route prepends 'statamic.cp.' producing a double prefix.
                    'edit_url' => route('statamic.cp.forms.edit', ['form' => $handle]).'#mailerlite',
                ];
            })
            ->values()
            ->all();

        return Inertia::render('MailerLiteDashboard', [
            'forms' => $forms,
            'settingsUrl' => cp_route('mailerlite.settings.edit'),
        ]);
    }
}
