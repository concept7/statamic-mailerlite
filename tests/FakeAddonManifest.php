<?php

namespace Concept7\StatamicMailerLite\Tests;

use Illuminate\Filesystem\Filesystem;
use Statamic\Addons\Manifest;

/** Exposes this package as a discovered addon under Testbench (workbench load, not a vendor install). */
class FakeAddonManifest extends Manifest
{
    public function __construct()
    {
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
        // No-op — installed.json doesn't list the package-under-test in Testbench.
    }
}
