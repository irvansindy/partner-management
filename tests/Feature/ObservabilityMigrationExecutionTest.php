<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Support\ObservabilityMigrationContract;
use Tests\TestCase;

class ObservabilityMigrationExecutionTest extends TestCase
{
    use ObservabilityMigrationContract;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
    }
}
