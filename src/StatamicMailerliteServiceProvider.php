<?php

namespace Concept7\StatamicMailerlite;

use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Concept7\StatamicMailerlite\Commands\StatamicMailerliteCommand;

class StatamicMailerliteServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        /*
         * This class is a Package Service Provider
         *
         * More info: https://github.com/spatie/laravel-package-tools
         */
        $package
            ->name('statamicmailerlite')
            ->hasConfigFile()
            ->hasViews()
            ->hasMigration('create_statamicmailerlite_table')
            ->hasCommand(StatamicMailerliteCommand::class);
    }
}
