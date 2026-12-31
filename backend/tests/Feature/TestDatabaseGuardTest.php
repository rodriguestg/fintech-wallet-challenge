<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

class TestDatabaseGuardTest extends TestCase
{
    public function test_suite_is_connected_to_the_test_database(): void
    {
        $this->assertSame('fintech_wallet_test', DB::scalar('SELECT DATABASE()'));
    }

    public function test_guard_rejects_the_development_database(): void
    {
        config(['database.connections.mysql.database' => 'fintech_wallet']);
        DB::purge();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('banco "fintech_wallet"');

        TestDatabaseGuard::ensureSafe($this->app);
    }

    public function test_guard_rejects_non_testing_environment(): void
    {
        $this->app['env'] = 'local';

        $this->expectException(RuntimeException::class);

        TestDatabaseGuard::ensureSafe($this->app);
    }
}
