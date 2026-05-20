<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Tests;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Spatie\Multitenancy\Models\Tenant;
use Spatie\Multitenancy\MultitenancyServiceProvider;
use Spatie\Multitenancy\Tasks\SwitchTenantDatabaseTask;

/**
 * D-12 — Phase 5 test base for Spatie-mode coverage. Existing TestCase
 * (AddonTestCase) stays in place for Mode A regression coverage.
 *
 * RESEARCH §Pitfall 5: tenant connections MUST be file-backed SQLite.
 * SwitchTenantDatabaseTask calls DB::purge() which destroys :memory:
 * connections, wiping the migrated schema between tenant->makeCurrent()
 * calls. File-backed survives the purge.
 */
abstract class MultitenantTestCase extends TestCase
{
    use DatabaseTransactions;

    protected Tenant $tenantA;

    protected Tenant $tenantB;

    /**
     * @param  Application  $app
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return array_merge(parent::getPackageProviders($app), [
            MultitenancyServiceProvider::class,
        ]);
    }

    /**
     * @param  Application  $app
     */
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        // parent set up: APP_KEY, database.default = testing (sqlite :memory:), statamic.editions.pro

        // RESEARCH §MultitenantTestCase Shape — tenant connection is
        // file-backed sqlite, NOT :memory: (Pitfall 5).
        $this->ensureTestingStorageDir();

        $app['config']->set('database.connections.tenant', [
            'driver' => 'sqlite',
            'database' => $this->tenantSqlitePath('shared'),
            'prefix' => '',
        ]);

        $app['config']->set('multitenancy.tenant_database_connection_name', 'tenant');
        $app['config']->set('multitenancy.switch_tenant_tasks', [
            SwitchTenantDatabaseTask::class,
        ]);
    }

    /**
     * Orchestra Testbench hook — called BEFORE RefreshDatabase / transactions
     * run but AFTER the application is booted. This is the canonical place to
     * load migrations that are not auto-discovered via loadMigrationsFrom().
     *
     * Spatie's PackageServiceProvider sets runsMigrations = false by default,
     * so the landlord tenants table stub is NOT auto-registered. Load the
     * fixture migration (a .php copy of Spatie's .php.stub) here so
     * RefreshDatabase creates the tenants table on the testing connection.
     *
     * Note: loadMigrationsFrom() globs '*.php' — it cannot resolve '.php.stub'
     * files directly. The fixture at tests/__fixtures__/migrations/ is a local
     * copy of the Spatie landlord migration with the correct .php extension.
     */
    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(
            __DIR__.'/__fixtures__/migrations'
        );
    }

    /**
     * Override to include both landlord and tenant connections in transactions.
     * No return type declared — both DatabaseTransactions and RefreshDatabase
     * traits declare this method without a return type; adding one here causes
     * a PHP fatal "Declaration must be compatible" error when tests mix in
     * RefreshDatabase via uses(RefreshDatabase::class).
     *
     * @return list<string>
     */
    protected function connectionsToTransact()
    {
        return ['testing', 'tenant'];
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Create the two tenant rows in the landlord (testing) DB. The
        // landlord migrations published by MultitenancyServiceProvider's
        // package include create_landlord_tenants_table — discovered by
        // RefreshDatabase via the provider's auto-published path.
        $this->ensureTenantSqliteFile($this->tenantSqlitePath('a'));
        $this->ensureTenantSqliteFile($this->tenantSqlitePath('b'));

        // Spatie's Tenant model has no $fillable set — unguard temporarily
        // so Tenant::create([...]) can mass-assign name/domain/database.
        // Model::unguard() / reguard() is the standard Laravel pattern for
        // seed and test setup (used by DatabaseSeeder::run() for example).
        Model::unguard();

        $this->tenantA = Tenant::create([
            'name' => 'Tenant A',
            'domain' => 'a.example.test',
            'database' => $this->tenantSqlitePath('a'),
        ]);

        $this->tenantB = Tenant::create([
            'name' => 'Tenant B',
            'domain' => 'b.example.test',
            'database' => $this->tenantSqlitePath('b'),
        ]);

        Model::reguard();

        // Migrate each tenant's SQLite file with the addon's tenant
        // migrations directory. realpath required because the path is
        // expressed absolutely via Storage path() — Laravel's migrator
        // otherwise resolves relative to the test's cwd.
        foreach ([$this->tenantA, $this->tenantB] as $tenant) {
            $tenant->execute(function (): void {
                // Point the tenant connection at the specific tenant's file
                // before running the migrate command. SwitchTenantDatabaseTask
                // (in switch_tenant_tasks) handles this when ->makeCurrent()
                // is called by ->execute() above.
                $this->artisan('migrate', [
                    '--path' => realpath(__DIR__.'/../database/migrations/tenant'),
                    '--database' => 'tenant',
                    '--realpath' => true,
                ]);
            });
        }
    }

    protected function tearDown(): void
    {
        // Tenant SQLite files are created per test class load; clean up
        // to avoid stale schema between unrelated test classes.
        foreach (['a', 'b', 'shared'] as $key) {
            $path = $this->tenantSqlitePath($key);
            if (file_exists($path)) {
                @unlink($path);
            }
        }

        parent::tearDown();
    }

    private function ensureTestingStorageDir(): void
    {
        $dir = dirname($this->tenantSqlitePath('a'));
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
    }

    private function ensureTenantSqliteFile(string $path): void
    {
        if (! file_exists($path)) {
            touch($path);
        }
    }

    private function tenantSqlitePath(string $key): string
    {
        // Use the addon's own tests/sqlite directory (gitignored in Plan 01
        // Task 1). Avoids polluting host storage_path() during test runs.
        return realpath(__DIR__.'/..').DIRECTORY_SEPARATOR.'tests'.DIRECTORY_SEPARATOR.'sqlite'.DIRECTORY_SEPARATOR.'tenant_'.$key.'.sqlite';
    }
}
