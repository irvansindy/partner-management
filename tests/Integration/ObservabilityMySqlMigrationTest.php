<?php

namespace Tests\Integration;

use Illuminate\Support\Facades\{DB, Schema};
use Tests\Support\ObservabilityMigrationContract;
use Tests\TestCase;

class ObservabilityMySqlMigrationTest extends TestCase
{
    use ObservabilityMigrationContract;

    private bool $scratchReady = false;

    protected function setUp(): void
    {
        parent::setUp();
        $database = getenv('OBSERVABILITY_MYSQL_DATABASE') ?: '';
        if (getenv('OBSERVABILITY_MYSQL_DISPOSABLE') !== '1'
            || !preg_match('/^observability_scratch_[a-z0-9_]+$/D', $database)) {
            throw new \RuntimeException('This test requires an explicitly enabled disposable observability_scratch_ database.');
        }
        config([
            'database.default' => 'observability_mysql',
            'database.connections.observability_mysql' => [
                'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306,
                'database' => $database, 'username' => 'root', 'password' => '',
                'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '', 'strict' => true,
            ],
        ]);
        DB::purge('observability_mysql');
        $this->assertSame($database, DB::selectOne('SELECT DATABASE() AS name')->name);
        $this->scratchReady = true;
        Schema::dropAllTables();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->scratchReady) Schema::dropAllTables();
        } finally {
            parent::tearDown();
        }
    }
}
