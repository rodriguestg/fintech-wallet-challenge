<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Tests\Support\TestDatabaseGuard;

trait CreatesApplication
{
    /**
     * Creates the application.
     */
    public function createApplication(): Application
    {
        $app = require __DIR__.'/../bootstrap/app.php';

        $app->make(Kernel::class)->bootstrap();

        // Antes de qualquer trait de banco: RefreshDatabase executa migrate:fresh.
        TestDatabaseGuard::ensureSafe($app);

        return $app;
    }
}
