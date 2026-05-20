<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite;

use Concept7\StatamicMailerLite\Activity\ActivityLogger;
use Concept7\StatamicMailerLite\MailerLite\Contracts\MailerLiteServiceInterface;
use Concept7\StatamicMailerLite\MailerLite\MailerLiteService;
use Concept7\StatamicMailerLite\Storage\AddonYamlDriver;
use Concept7\StatamicMailerLite\Storage\StorageDriverInterface;
use Concept7\StatamicMailerLite\Storage\StorageMode;
use Concept7\StatamicMailerLite\Storage\TenancyDetector;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Statamic\Facades\CP\Nav;
use Statamic\Facades\Form;
use Statamic\Facades\Permission;
use Statamic\Providers\AddonServiceProvider;
use Statamic\Statamic;

class StatamicMailerLiteServiceProvider extends AddonServiceProvider
{
    /**
     * Vite bundle — registered via parent's bootVite(). Output at public/build/.
     * The parent's $vite property accepts associative arrays at runtime; @var
     * is omitted to avoid PHPStan covariance errors.
     */
    protected $vite = [
        'input' => ['resources/js/cp/index.js'],
        'publicDirectory' => 'public',
    ];

    /**
     * Register the storage-driver container binding (scoped per request/job) plus
     * the stateless service singletons.
     *
     * Consume only via app(StorageDriverInterface::class) / constructor injection —
     * static accessors bypass forgetScopedInstances() and break tenant isolation.
     *
     * See documentation.md § Phase 1 STOR-03 + D-10 + D-11 + § Phase 5 D-15 + D-16
     * + § Threats T-TENANT-LEAK-VIA-SINGLETON + T-FACADE-CACHE-LEAK.
     */
    public function register(): void
    {
        parent::register();

        $this->app->scoped(StorageDriverInterface::class, function ($app): StorageDriverInterface {
            // All three arms delegate to AddonYamlDriver per Phase 5 D-15 + D-16.
            // Arms kept separate (not collapsed) so adding a fourth StorageMode case
            // surfaces as a PHPStan exhaustiveness error.
            return match (TenancyDetector::resolveStorageMode()) {
                StorageMode::Yaml => $app->make(AddonYamlDriver::class),
                StorageMode::SpatieFile => $app->make(AddonYamlDriver::class),
                StorageMode::SpatieDatabase => $app->make(AddonYamlDriver::class),
            };
        });

        // Stateless singletons — Phase 2 D-20. Interface->concrete binding lets the Job
        // type-hint the interface and tests mock it (final classes can't be Mockery-mocked).
        $this->app->singleton(MailerLiteServiceInterface::class, MailerLiteService::class);
        $this->app->singleton(ActivityLogger::class);
    }

    /**
     * Boot wiring — migrations, permissions, nav, form section, rate limiters.
     *
     * Listeners auto-discovered from src/Listeners/ by parent; adding explicit
     * Event::listen calls would double-fire each listener.
     *
     * See documentation.md § Phase 2 D-02 + D-21 + § Phase 3 D-05 + D-23.
     */
    public function boot(): void
    {
        parent::boot();

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations/landlord');

        Statamic::booted(function (): void {
            $this->registerCpPermission();
            $this->registerCpNav();
            $this->registerFormSection();
        });

        $this->registerTestConnectionRateLimiter();
        $this->registerRetryRateLimiter();
    }

    /**
     * Register the `configure mailerlite` CP permission. Super-user bypass is automatic.
     *
     * See documentation.md § Phase 3 D-12 + SET-05.
     */
    private function registerCpPermission(): void
    {
        Permission::group('mailerlite', __('MailerLite'), function (): void {
            Permission::register('configure mailerlite', function ($permission): void {
                $permission
                    ->label(__('Configure MailerLite'))
                    ->description(__('Edit the MailerLite API key and per-form configuration.'));
            });
        });
    }

    /**
     * Top-level CP nav: Concept7 lockup parent → MailerLite child.
     *
     * 'Top Level' is the canonical Statamic section key (not a translated label).
     * `->can('configure mailerlite')` on both nodes hides the entry for unauthorized users.
     *
     * See documentation.md § Phase 4 D-13 + § Threats T-04-NAV-LEAK.
     */
    private function registerCpNav(): void
    {
        $c7Icon = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M 10 4 A 8 8 0 1 0 10 20"/><path d="M 14 4 L 22 4 L 14 20"/></svg>';

        Nav::extend(function ($nav) use ($c7Icon): void {
            $nav->create(__('Concept7'))
                ->section('Top Level')
                ->icon($c7Icon)
                ->can('configure mailerlite')
                ->children([
                    $nav->item(__('MailerLite'))
                        ->route('mailerlite.dashboard')
                        ->icon('mail')
                        ->can('configure mailerlite'),
                ]);
        });
    }

    /**
     * Register the per-form MailerLite section (enabled toggle + mappings replicator + groups).
     *
     * D-07 (form_field dropdown sourced from parent blueprint) is DEFERRED — falls back to
     * a `text` input. mailerlite_field uses max_items:1 so Relationship::process() returns
     * a scalar string matching mapFields()'s typed shape.
     *
     * Copywriting strings are verbatim from UI-SPEC — do NOT paraphrase.
     *
     * See documentation.md § Phase 3 D-04 + D-06 + D-07 + FORM-01..FORM-03.
     */
    private function registerFormSection(): void
    {
        Form::appendConfigFields('*', 'MailerLite', [
            'enabled' => [
                'type' => 'toggle',
                'display' => __('MailerLite sync'),
                'instructions' => __('When enabled, submissions to this form sync to MailerLite as subscribers.'),
                'default' => false,
            ],
            'mappings' => [
                'type' => 'replicator',
                'display' => __('Field mapping'),
                'instructions' => __('Add a row to map a form field to a MailerLite subscriber field.'),
                'sets' => [
                    'main' => [
                        'sets' => [
                            'mapping' => [
                                'display' => __('Mapping'),
                                'fields' => [
                                    [
                                        'handle' => 'form_field',
                                        // D-07 deferred — fallback to text input. See § Phase 3 D-07.
                                        'field' => [
                                            'type' => 'text',
                                            'display' => __('Form field'),
                                        ],
                                    ],
                                    [
                                        'handle' => 'mailerlite_field',
                                        'field' => [
                                            'type' => 'mailerlite_field',
                                            'display' => __('MailerLite field'),
                                            // max_items:1 makes Relationship::process() return a scalar string
                                            // (not an array) — required by mapFields() typed-shape check.
                                            'max_items' => 1,
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'groups' => [
                'type' => 'mailerlite_group',
                'display' => __('Groups'),
                'instructions' => __('Subscribers will be added to every group selected here.'),
            ],
        ]);
    }

    /**
     * Test-connection rate limiter — 5/min/user.
     *
     * Route applies throttle:mailerlite-test-connection middleware (both halves required).
     * See documentation.md § Phase 3 D-11 + SET-04 + § Threats T-TEST-CONNECTION-LOCKOUT.
     */
    private function registerTestConnectionRateLimiter(): void
    {
        RateLimiter::for('mailerlite-test-connection', function (Request $request): Limit {
            // getAuthIdentifier() works with both Statamic users and any Authenticatable.
            $userId = $request->user()?->getAuthIdentifier();

            return Limit::perMinute(5)->by((string) $userId);
        });
    }

    /**
     * Retry rate limiter — 5/min/user. Mirrors the test-connection limiter exactly.
     *
     * Mitigates T-04-RETRY-STAMPEDE — see documentation.md § Phase 4 D-11 + § Threats.
     */
    private function registerRetryRateLimiter(): void
    {
        RateLimiter::for('mailerlite-retry', function (Request $request): Limit {
            $userId = $request->user()?->getAuthIdentifier();

            return Limit::perMinute(5)->by((string) $userId);
        });
    }

    /**
     * Schedule the activity-log prune command daily.
     *
     * See documentation.md § Phase 4 D-12.
     */
    protected function schedule(Schedule $schedule): void
    {
        $schedule->command('mailerlite:prune-activity-log')->daily();
    }
}
