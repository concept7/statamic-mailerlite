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
     * Set a deterministic APP_KEY so Crypt::encryptString / decryptString work in tests.
     *
     * RESEARCH.md §Pitfall 2 stated Orchestra Testbench's default APP_KEY would carry
     * over automatically — verified false at Plan 01-03 RED-phase: Statamic\Testing\AddonTestCase
     * does not load Testbench's .env.example, so app.key is empty and Crypt throws
     * MissingAppKeyException. Set it explicitly here. The locked value matches the
     * one Pitfall 2 documents so tests are deterministic.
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

        // Phase 2 / RESEARCH Pitfall 7 — Statamic\Testing\AddonTestCase does NOT
        // override Testbench's default file-path SQLite. Force in-memory so
        // loadMigrationsFrom() + RefreshDatabase wire up cleanly for Phase 2's
        // mailerlite_activity_log table (D-21).
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);

        // Phase 3 / SettingsControllerTest — tests create multiple Statamic users
        // (permitted, super, non-permitted). Statamic's CP CountUsers middleware
        // throws StatamicProRequiredException when user count > 1 and pro = false.
        // Enable pro for the test environment so HTTP tests can create multiple users.
        $app['config']->set('statamic.editions.pro', true);
    }
}
