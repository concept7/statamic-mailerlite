<?php

namespace Concept7\StatamicMailerLite\Tests;

use Illuminate\Filesystem\Filesystem;
use Statamic\Addons\Manifest;

/**
 * Stand-in for Statamic's Manifest that exposes this package as a discovered
 * addon without needing it present in vendor/composer/installed.json (which
 * isn't the case under Orchestra Testbench because the package-under-test
 * is loaded as a workbench provider, not a real vendor install).
 */
class FakeAddonManifest extends Manifest
{
    public function __construct()
    {
        // Provide the parent constructor with throwaway args — we override
        // every method that reads them.
        parent::__construct(new Filesystem, '/', '/tmp/statamic-mailerlite-tests-addons-manifest.php');
    }

    public function addons()
    {
        return collect([
            'concept7/statamic-mailerlite' => [
                'id' => 'concept7/statamic-mailerlite',
                'slug' => 'statamic-mailerlite',
                'editions' => [],
                'version' => '0.0.0',
                'raw_version' => '0.0.0',
                'namespace' => 'Concept7\\StatamicMailerLite',
                'autoload' => 'src',
                'provider' => 'Concept7\\StatamicMailerLite\\StatamicMailerLiteServiceProvider',
                'name' => 'Statamic MailerLite',
                'url' => null,
                'description' => null,
                'developer' => 'Concept7',
                'developerUrl' => null,
                'email' => null,
            ],
        ]);
    }

    public function build()
    {
        // No-op: the real implementation reads vendor/composer/installed.json,
        // which doesn't contain our package-under-test in the testbench env.
    }
}
