<?php

namespace Concept7\StatamicMailerLite\Tests;

use Concept7\StatamicMailerLite\StatamicMailerLiteServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use Statamic\Providers\StatamicServiceProvider;
use Statamic\Statamic;

class TestCase extends Orchestra
{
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
        $app['config']->set('database.default', 'testing');
        $app['config']->set('statamic.stache.watcher', false);
        $app['config']->set('statamic.stache.stores', []);
    }
}
