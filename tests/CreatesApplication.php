<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;

trait CreatesApplication
{
    /**
     * Creates the application.
     *
     * @return \Illuminate\Foundation\Application
     */
    public function createApplication()
    {
        $app = require __DIR__.'/../bootstrap/app.php';

        $app->make(Kernel::class)->bootstrap();

        // Tests delete and overwrite rows freely. On 2026-11-12 one ran against the local MySQL and
        // wiped the settings table (the T&C came back as a test placeholder). Refuse anything but the
        // throwaway in-memory database, before any test can touch a real one.
        $default = $app['config']->get('database.default');
        $database = $app['config']->get("database.connections.{$default}.database");
        if ($default !== 'sqlite' || $database !== ':memory:') {
            throw new \RuntimeException(
                "Tests must run on the in-memory sqlite database, not [{$default}:{$database}]. Check phpunit.xml."
            );
        }

        return $app;
    }
}
