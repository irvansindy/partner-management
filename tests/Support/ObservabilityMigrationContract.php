<?php

namespace Tests\Support;

use App\Models\{ActivityLogs, AuditEvent, AuditEventChange, MasterActivityLog, OperationRun, RequestLog};
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

trait ObservabilityMigrationContract
{
    /** @test */
    public function fresh_expansion_retains_schema_and_audit_data_during_code_rollback_and_reapply(): void
    {
        $this->createLegacyTables();
        $migration = $this->observabilityMigration();
        $migration->up();
        $this->assertExpandedSchema();
        $event = AuditEvent::create(['event' => 'office.updated', 'action' => 'update']);
        $event->changes()->create(['field' => 'name', 'old_value' => 'Before', 'new_value' => 'After']);
        OperationRun::create(['operation' => 'test.import', 'started_at' => now()]);

        $migration->down();
        $migration->down();
        $this->assertExpandedSchema();
        $this->assertSame(1, AuditEvent::count());
        $this->assertSame('After', AuditEventChange::query()->sole()->new_value);
        $this->assertSame(1, OperationRun::count());

        $this->observabilityMigration()->up();
        $this->assertExpandedSchema();
        $this->assertSame(1, AuditEvent::count());
    }

    /** @test */
    public function preexisting_legacy_columns_and_their_values_survive_rollback(): void
    {
        $this->createLegacyTables(true);
        Schema::table('request_logs', function (Blueprint $table) {
            $table->uuid('request_id')->nullable();
            $table->unsignedSmallInteger('status_code')->nullable();
        });
        Schema::table('master_activity_logs', function (Blueprint $table) {
            $table->uuid('request_id')->nullable();
            $table->string('actor_type', 20)->nullable();
        });
        $id = '066f7f8a-97f2-4a8f-8ad2-d716738e158f';
        DB::table('request_logs')->insert(['request_id' => $id, 'status_code' => 201]);
        DB::table('master_activity_logs')->insert(['user_id' => 7, 'request_id' => $id, 'actor_type' => 'user']);
        DB::table('blocked_requests')->insert(['type' => 'RATE_LIMIT', 'ip' => '0.0.0.0', 'time' => '2026-11-01 10:00:00']);

        $migration = $this->observabilityMigration();
        $migration->up();
        $migration->down();
        $this->assertTrue(Schema::hasColumn('blocked_requests', 'time'));
        $this->assertTrue(Schema::hasColumn('request_logs', 'request_id'));
        $this->assertTrue(Schema::hasColumn('master_activity_logs', 'actor_type'));
        $this->assertSame($id, RequestLog::query()->sole()->request_id);
        $this->assertSame(201, (int) RequestLog::query()->sole()->status_code);
        $this->assertSame($id, MasterActivityLog::query()->sole()->request_id);
        $this->assertSame('2026-11-01 10:00:00', DB::table('blocked_requests')->value('time'));
    }

    /** @test */
    public function existing_observability_tables_with_custom_columns_and_records_are_preserved(): void
    {
        $this->createLegacyTables();
        $this->observabilityMigration()->up();
        Schema::table('audit_events', fn (Blueprint $table) => $table->string('legacy_tag')->nullable());
        AuditEvent::create(['event' => 'previous.audit', 'action' => 'create', 'legacy_tag' => 'owned-by-earlier-release']);
        OperationRun::create(['operation' => 'previous.import', 'started_at' => now()]);

        $migration = $this->observabilityMigration();
        $migration->up();
        $migration->up();
        $migration->down();
        $this->assertTrue(Schema::hasColumn('audit_events', 'legacy_tag'));
        $this->assertSame('owned-by-earlier-release', AuditEvent::query()->sole()->legacy_tag);
        $this->assertSame('previous.import', OperationRun::query()->sole()->operation);
    }

    /** @test */
    public function a_partial_forward_failure_can_resume_without_losing_completed_steps(): void
    {
        $this->createLegacyTables();
        Schema::drop('blocked_requests');
        try {
            $this->observabilityMigration()->up();
            $this->fail('Missing prerequisite table should fail the migration.');
        } catch (QueryException $error) {
            $this->assertTrue(Schema::hasTable('audit_events'));
            $this->assertTrue(Schema::hasColumn('request_logs', 'request_id'));
        }
        AuditEvent::create(['event' => 'partial.audit', 'action' => 'create']);
        $this->createBlockedRequests();
        $migration = $this->observabilityMigration();
        $migration->up();
        $migration->up();
        $this->assertExpandedSchema();
        $this->assertSame('partial.audit', AuditEvent::query()->sole()->event);
        $migration->down();
        $this->assertSame(1, AuditEvent::count());
    }

    /** @test */
    public function legacy_readers_and_writers_work_before_expansion_after_expansion_and_after_rollback(): void
    {
        $this->createLegacyTables();
        $this->writeLegacyRecords('before');
        $migration = $this->observabilityMigration();
        $migration->up();
        $this->writeLegacyRecords('expanded');
        $migration->down();
        $this->writeLegacyRecords('rollback');

        $this->assertSame(['before', 'expanded', 'rollback'], RequestLog::orderBy('id')->pluck('url')->all());
        $masters = MasterActivityLog::orderBy('id')->get();
        $this->assertCount(3, $masters);
        $this->assertSame(['stage' => 'before'], $masters[0]->action);
        $this->assertSame(['stage' => 'rollback'], $masters[2]->logs()->sole()->data);
        $this->assertSame(3, ActivityLogs::count());
        $this->assertSame(3, DB::table('blocked_requests')->count());
    }

    /** @test */
    public function rollback_without_an_ownership_history_leaves_existing_schema_untouched(): void
    {
        $this->createLegacyTables(true);
        DB::table('blocked_requests')->insert(['type' => 'RATE_LIMIT', 'ip' => '0.0.0.0', 'time' => '2026-11-01 10:00:00']);
        $migration = $this->observabilityMigration();
        $migration->down();
        $migration->down();
        $this->assertSame(1, DB::table('blocked_requests')->count());
        $this->assertTrue(Schema::hasColumn('blocked_requests', 'time'));
        $this->assertFalse(Schema::hasTable('audit_events'));
    }

    /** @test */
    public function artisan_rollback_updates_migration_history_and_reapply_preserves_audit_rows(): void
    {
        $this->createLegacyTables();
        $path = 'database/migrations/2026_11_05_000002_expand_observability_foundation.php';
        $migrationName = '2026_11_05_000002_expand_observability_foundation';
        $this->artisan('migrate', ['--path' => $path, '--force' => true])->assertExitCode(0);
        $this->assertSame(1, DB::table('migrations')->where('migration', $migrationName)->count());
        AuditEvent::create(['event' => 'retained.audit', 'action' => 'create']);

        $this->artisan('migrate:rollback', ['--path' => $path, '--step' => 1, '--force' => true])->assertExitCode(0);
        $this->assertSame(0, DB::table('migrations')->where('migration', $migrationName)->count());
        $this->assertExpandedSchema();
        $this->assertSame('retained.audit', AuditEvent::query()->sole()->event);

        $this->artisan('migrate', ['--path' => $path, '--force' => true])->assertExitCode(0);
        $this->assertSame(1, DB::table('migrations')->where('migration', $migrationName)->count());
        $this->assertSame(1, AuditEvent::count());
    }

    private function observabilityMigration(): \ExpandObservabilityFoundation
    {
        require_once database_path('migrations/2026_11_05_000002_expand_observability_foundation.php');
        return new \ExpandObservabilityFoundation();
    }

    private function assertExpandedSchema(): void
    {
        foreach (['audit_events', 'audit_event_changes', 'operation_runs', 'request_logs', 'master_activity_logs', 'activity_logs', 'blocked_requests'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
        foreach (['request_id', 'user_id', 'actor_type', 'method', 'route_name', 'status_code', 'duration_ms', 'response_size'] as $column) {
            $this->assertTrue(Schema::hasColumn('request_logs', $column), $column);
        }
        $this->assertTrue(Schema::hasColumn('master_activity_logs', 'request_id'));
        $this->assertTrue(Schema::hasColumn('master_activity_logs', 'actor_type'));
        $this->assertTrue(Schema::hasColumn('blocked_requests', 'time'));
    }

    private function createLegacyTables(bool $blockedHasTime = false): void
    {
        Schema::create('request_logs', function (Blueprint $table) {
            $table->id();
            $table->string('type')->default('REQUEST');
            $table->ipAddress('ip')->nullable();
            $table->json('user_agent')->nullable();
            $table->string('url')->nullable();
            $table->json('extra')->nullable();
            $table->timestamp('time')->nullable();
            $table->timestamps();
        });
        Schema::create('master_activity_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('user_id');
            $table->json('action')->nullable();
            $table->timestamps();
        });
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('master_activity_log_id');
            $table->unsignedInteger('user_id')->nullable();
            $table->string('action');
            $table->string('description')->nullable();
            $table->string('model_type')->nullable();
            $table->unsignedBigInteger('model_id')->nullable();
            $table->json('data')->nullable();
            $table->string('ip_address')->nullable();
            $table->timestamps();
        });
        $this->createBlockedRequests($blockedHasTime);
    }

    private function createBlockedRequests(bool $hasTime = false): void
    {
        Schema::create('blocked_requests', function (Blueprint $table) use ($hasTime) {
            $table->id();
            $table->string('type');
            $table->ipAddress('ip');
            if ($hasTime) $table->timestamp('time')->nullable();
            $table->timestamps();
        });
    }

    private function writeLegacyRecords(string $stage): void
    {
        RequestLog::create(['type' => 'REQUEST', 'url' => $stage]);
        $master = MasterActivityLog::create(['user_id' => 7, 'action' => ['stage' => $stage]]);
        ActivityLogs::create(['master_activity_log_id' => $master->id, 'action' => 'create', 'data' => ['stage' => $stage]]);
        DB::table('blocked_requests')->insert(['type' => 'RATE_LIMIT', 'ip' => '0.0.0.0']);
    }
}
