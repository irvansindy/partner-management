<?php

namespace Tests\Feature;

use App\Audit\AuditLogger;
use App\Audit\AuditContext;
use App\Models\AuditEvent;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AuditLoggerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $this->createAuditTables();

        $request = Request::create('/office-setting', 'POST', [], [], [], [
            'REMOTE_ADDR' => '203.0.113.42',
            'HTTP_USER_AGENT' => 'Audit Test Browser ua-secret',
        ]);
        $request->attributes->set('request_id', '066f7f8a-97f2-4a8f-8ad2-d716738e158f');
        $this->app->instance('request', $request);
    }

    /** @test */
    public function it_persists_a_redacted_event_and_field_changes(): void
    {
        $event = app(AuditLogger::class)->log(
            'office.updated',
            'update',
            null,
            ['name' => 'Old Office', 'password' => 'old-secret'],
            ['name' => 'New Office', 'password' => 'new-secret'],
            'Office updated'
        );

        $this->assertInstanceOf(AuditEvent::class, $event);
        $this->assertSame('office.updated', $event->event);
        $this->assertSame('066f7f8a-97f2-4a8f-8ad2-d716738e158f', $event->request_id);
        $this->assertCount(2, $event->changes);
        $this->assertSame('[REDACTED]', $event->changes->firstWhere('field', 'password')->old_value);
    }

    /** @test */
    public function persistence_failure_is_logged_without_becoming_an_application_error(): void
    {
        Schema::drop('audit_event_changes');
        Log::spy();

        $result = app(AuditLogger::class)->log(
            'office.updated',
            'update',
            null,
            ['name' => 'Old'],
            ['name' => 'New']
        );

        $this->assertNull($result);
        Log::shouldHaveReceived('warning')->once();
    }

    /** @test */
    public function nested_changes_and_metadata_are_redacted_before_persistence(): void
    {
        $before = ['profile' => ['password' => 'before-secret', 'status' => 'pending']];
        $after = ['profile' => ['password' => 'after-secret', 'status' => 'approved']];
        $event = app(AuditLogger::class)->log('profile.updated', 'update', null, $before, $after, null, [
            'current_password' => 'current-secret',
            'nested' => ['account_number' => 'bank-secret'],
            'attachment' => (object) ['data' => 'binary-secret'],
        ]);

        $this->assertNotNull($event);
        $stored = $event->fresh('changes');
        $encoded = $stored->toJson();
        foreach (['before-secret', 'after-secret', 'current-secret', 'bank-secret', 'binary-secret', 'ua-secret'] as $secret) {
            $this->assertStringNotContainsString($secret, $encoded);
        }
        $this->assertSame('approved', $stored->changes->sole()->new_value['status']);
        $this->assertTrue($stored->changes->sole()->sensitive);
        $this->assertSame('after-secret', $after['profile']['password']);
    }

    /** @test */
    public function context_failure_and_failed_fallback_do_not_escape(): void
    {
        $context = \Mockery::mock(AuditContext::class);
        $context->shouldReceive('values')->once()->andThrow(new \RuntimeException('context secret'));
        $this->app->instance(AuditContext::class, $context);
        Log::shouldReceive('warning')->once()->andThrow(new \RuntimeException('log unavailable'));

        $this->assertNull(app(AuditLogger::class)->log('office.updated', 'update'));
        $this->assertSame(0, AuditEvent::count());
    }

    /** @test */
    public function database_failure_and_failed_fallback_do_not_escape(): void
    {
        Schema::drop('audit_event_changes');
        Log::shouldReceive('warning')->once()->andThrow(new \RuntimeException('log unavailable'));

        $this->assertNull(app(AuditLogger::class)->log('office.updated', 'update', null, ['name' => 'A'], ['name' => 'B']));
        $this->assertSame(0, AuditEvent::count());
        $this->assertSame(0, DB::transactionLevel());
    }

    /** @test */
    public function fallback_reports_only_safe_context_and_not_exception_contents(): void
    {
        $context = \Mockery::mock(AuditContext::class);
        $context->shouldReceive('values')->once()->andThrow(new \RuntimeException('password=credential-secret'));
        $this->app->instance(AuditContext::class, $context);
        Log::shouldReceive('warning')->once()->with('Audit persistence failed', \Mockery::on(function ($context) {
            $this->assertSame('066f7f8a-97f2-4a8f-8ad2-d716738e158f', $context['request_id']);
            $this->assertSame(\RuntimeException::class, $context['exception']);
            $this->assertStringNotContainsString('credential-secret', json_encode($context));
            return true;
        }));
        $this->assertNull(app(AuditLogger::class)->log('office.updated', 'update'));
    }

    /** @test */
    public function audit_waits_for_outer_commit_and_is_discarded_on_rollback(): void
    {
        $logger = app(AuditLogger::class);
        DB::beginTransaction();
        $logger->afterCommit('outer.updated', 'update');
        DB::beginTransaction();
        $logger->afterCommit('inner.updated', 'update');
        DB::commit();
        $this->assertSame(0, AuditEvent::count());
        DB::commit();
        $this->assertSame(2, AuditEvent::count());

        DB::beginTransaction();
        $logger->afterCommit('rolled_back.updated', 'update');
        DB::rollBack();
        DB::transaction(fn () => null);
        $this->assertSame(2, AuditEvent::count());
    }

    /** @test */
    public function failed_after_commit_audit_does_not_turn_a_committed_business_write_into_an_error(): void
    {
        Schema::create('business_records', fn (Blueprint $table) => $table->id());
        Schema::drop('audit_event_changes');
        Log::shouldReceive('warning')->once()->andThrow(new \RuntimeException('log unavailable'));

        $result = DB::transaction(function () {
            DB::table('business_records')->insert(['id' => 1]);
            app(AuditLogger::class)->afterCommit('office.updated', 'update', null, ['name' => 'A'], ['name' => 'B']);
            return 'committed';
        });
        $this->assertSame('committed', $result);
        $this->assertSame(1, DB::table('business_records')->count());
        $this->assertSame(0, AuditEvent::count());
        $this->assertSame(0, DB::transactionLevel());
    }

    /** @test */
    public function failed_after_commit_registration_is_nonfatal(): void
    {
        DB::shouldReceive('afterCommit')->once()->andThrow(new \RuntimeException('registration unavailable'));
        Log::shouldReceive('warning')->once()->andThrow(new \RuntimeException('log unavailable'));

        app(AuditLogger::class)->afterCommit('office.updated', 'update');
        $this->addToAssertionCount(1);
    }

    private function createAuditTables(): void
    {
        Schema::create('audit_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('request_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('actor_type');
            $table->string('event');
            $table->string('action');
            $table->string('model_type')->nullable();
            $table->unsignedBigInteger('model_id')->nullable();
            $table->text('description')->nullable();
            $table->string('route')->nullable();
            $table->string('method', 10)->nullable();
            $table->string('ip_hash', 64)->nullable();
            $table->string('user_agent')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        Schema::create('audit_event_changes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('audit_event_id');
            $table->string('field');
            $table->json('old_value')->nullable();
            $table->json('new_value')->nullable();
            $table->boolean('sensitive')->default(false);
            $table->timestamps();
        });
    }
}
