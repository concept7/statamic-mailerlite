<?php

declare(strict_types=1);

namespace Concept7\StatamicMailerLite\Tests;

use Concept7\StatamicMailerLite\StatamicMailerLiteServiceProvider;
use Illuminate\Foundation\Application;
use Statamic\Testing\AddonTestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected string $addonServiceProvider = StatamicMailerLiteServiceProvider::class;

    /**
     * Set deterministic test config. APP_KEY is no longer load-bearing (Phase 6 D-03
     * removed the Crypt encryption boundary) but keeping the deterministic value
     * avoids spurious test-env churn.
     *
     * The $app parameter intentionally remains untyped on the signature —
     * Statamic\Testing\AddonTestCase (and its Orchestra Testbench parent) declares
     * it untyped, and PHP's LSP-style signature compatibility check rejects
     * narrowing it to Application here. PHPDoc carries the intent.
     *
     * @param  Application  $app
     */
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('app.key', 'AckfSECXIvnK5r28GVIWUAxmbBSjTsmF');

        // Phase 3 / CP HTTP tests — tests create multiple Statamic users
        // (permitted, super, non-permitted). Statamic's CP CountUsers middleware
        // throws StatamicProRequiredException when user count > 1 and pro = false.
        // Enable pro for the test environment so HTTP tests can create multiple users.
        $app['config']->set('statamic.editions.pro', true);
    }
}
