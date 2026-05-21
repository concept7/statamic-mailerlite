<?php

namespace Concept7\StatamicMailerLite\Tests;

use Concept7\StatamicMailerLite\Fieldtypes\MailerLiteFieldFieldtype;
use Concept7\StatamicMailerLite\Fieldtypes\MailerLiteGroupFieldtype;
use Concept7\StatamicMailerLite\StatamicMailerLiteServiceProvider;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Facade;
use Orchestra\Testbench\TestCase as Orchestra;
use Statamic\Addons\AddonRepository;
use Statamic\Addons\Manifest;
use Statamic\Providers\StatamicServiceProvider;
use Statamic\Statamic;

class TestCase extends Orchestra
{
    /**
     * Per-test temporary directory used for the Statamic forms store
     * and the addon settings file. Cleaned up in tearDown.
     */
    protected string $tempPath = '';

    protected function getPackageProviders($app)
    {
        return [
            StatamicServiceProvider::class,
            StatamicMailerLiteServiceProvider::class,
        ];
    }

    protected function getPackageAliases($app)
    {
        return [
            'Statamic' => Statamic::class,
        ];
    }

    public function getEnvironmentSetUp($app)
    {
        $this->tempPath = sys_get_temp_dir().'/statamic-mailerlite-'.uniqid();
        $filesystem = new Filesystem;
        $filesystem->makeDirectory($this->tempPath.'/forms', 0755, true, true);
        $filesystem->makeDirectory($this->tempPath.'/addons', 0755, true, true);

        $app['config']->set('database.default', 'testing');
        $app['config']->set('statamic.stache.watcher', false);
        $app['config']->set('statamic.stache.stores', []);
        $app['config']->set('statamic.forms.forms', $this->tempPath.'/forms');

        // Statamic resolves addon settings yaml from resource_path('addons/<slug>.yaml').
        // resource_path() goes through Application::resourcePath() which is hardcoded
        // to basePath('resources') in Laravel 12 — there's no useResourcePath() helper.
        // The setAddonApiKey() helper below writes directly to resource_path() and we
        // delete it in tearDown to keep tests isolated.

        // Statamic's ExtensionServiceProvider binds the real Manifest in register().
        // Replace it here (after providers register, before BootProviders fires) with
        // a fake that exposes our addon — otherwise Addon::all() is empty in tests,
        // AddonServiceProvider::getAddon() returns null, and bootAddon() never runs.
        $app->instance(Manifest::class, new FakeAddonManifest);

        // The AddonRepository facade may already have a resolved instance from a
        // prior test; clear it so it re-reads the Manifest we just bound.
        Facade::clearResolvedInstance(AddonRepository::class);
        $app->forgetInstance(AddonRepository::class);
    }

    protected function tearDown(): void
    {
        if ($this->tempPath !== '' && is_dir($this->tempPath)) {
            (new Filesystem)->deleteDirectory($this->tempPath);
        }

        // Per-test addon settings yaml is written under resource_path('addons') by
        // setAddonApiKey(). Remove just our file so other tests stay clean.
        $addonSettings = resource_path('addons/statamic-mailerlite.yaml');

        if (is_file($addonSettings)) {
            unlink($addonSettings);
        }

        // Fieldtype static caches survive between Pest tests in the same PHP
        // process; flush them so per-api-key cached entries do not leak across
        // tests (e.g. a test that primes the cache then a later test that
        // expects a fresh fetch).
        MailerLiteFieldFieldtype::flushCache();
        MailerLiteGroupFieldtype::flushCache();

        parent::tearDown();
    }

    /**
     * Helper: write the addon's settings yaml so Addon::setting('api_key') returns the given value.
     * Pass null/empty string to remove the file (blank api key path).
     */
    protected function setAddonApiKey(?string $apiKey): void
    {
        $directory = resource_path('addons');
        $path = $directory.'/statamic-mailerlite.yaml';

        if (blank($apiKey)) {
            if (is_file($path)) {
                unlink($path);
            }

            return;
        }

        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        file_put_contents($path, "api_key: '{$apiKey}'\n");
    }
}
