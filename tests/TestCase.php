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

        // Without this fake, Addon::all() is empty under Testbench and bootAddon() never fires.
        $app->instance(Manifest::class, new FakeAddonManifest);

        Facade::clearResolvedInstance(AddonRepository::class);
        $app->forgetInstance(AddonRepository::class);
    }

    protected function tearDown(): void
    {
        if ($this->tempPath !== '' && is_dir($this->tempPath)) {
            (new Filesystem)->deleteDirectory($this->tempPath);
        }

        $addonSettings = resource_path('addons/statamic-mailerlite.yaml');

        if (is_file($addonSettings)) {
            unlink($addonSettings);
        }

        // Fieldtype static caches outlive Pest tests in one PHP process — flush to prevent leakage.
        MailerLiteFieldFieldtype::flushCache();
        MailerLiteGroupFieldtype::flushCache();

        parent::tearDown();
    }

    /** Pass null/empty to remove the file (blank api key path). */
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
