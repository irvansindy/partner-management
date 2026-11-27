<?php

namespace Tests\Feature;

use App\Models\OperationRun;
use App\Observability\OperationRunRecorder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class OperationRunRecorderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        Schema::create('operation_runs', function (Blueprint $table) {
            $table->id();
            $table->uuid('request_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('actor_type', 20)->default('system');
            $table->string('operation');
            $table->string('status', 30)->default('running');
            $table->json('stats')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->unsignedBigInteger('duration_ms')->nullable();
            $table->timestamps();
        });
    }

    /** @test */
    public function it_records_completion_context_and_only_safe_aggregate_stats(): void
    {
        $requestId = '0d85f4d3-071f-46a1-8739-44baef07164c';
        request()->attributes->set('request_id', $requestId);
        $recorder = app(OperationRunRecorder::class);

        $context = $recorder->start('postal_codes.import');
        $recorder->complete($context, [
            'inserted' => 4,
            'existing' => 2,
            'dry_run' => false,
            'source_row' => 'sensitive-value',
            'path' => '/private/source.csv',
        ]);

        $run = OperationRun::query()->sole();
        $this->assertSame($requestId, $run->request_id);
        $this->assertSame('system', $run->actor_type);
        $this->assertSame('postal_codes.import', $run->operation);
        $this->assertSame('completed', $run->status);
        $this->assertNotNull($run->finished_at);
        $this->assertNotNull($run->duration_ms);
        $this->assertSame(['inserted' => 4, 'existing' => 2, 'dry_run' => false], $run->stats);
        $this->assertStringNotContainsString('sensitive-value', json_encode($run->getAttributes()));
        $this->assertStringNotContainsString('/private/source.csv', json_encode($run->getAttributes()));
    }

    /** @test */
    public function it_records_failure_without_persisting_exception_details(): void
    {
        $recorder = app(OperationRunRecorder::class);
        $context = $recorder->start('regions.valtera_import');

        $recorder->fail($context, new \RuntimeException('private input data must not be stored'));

        $run = OperationRun::query()->sole();
        $this->assertSame('failed', $run->status);
        $this->assertNotNull($run->finished_at);
        $this->assertNotNull($run->duration_ms);
        $this->assertStringNotContainsString('private input data', json_encode($run->getAttributes()));
    }

    /** @test */
    public function it_records_the_authenticated_user_as_actor(): void
    {
        Auth::shouldReceive('id')->once()->andReturn(47);
        $recorder = app(OperationRunRecorder::class);

        $recorder->start('postal_codes.import');

        $run = OperationRun::query()->sole();
        $this->assertSame(47, $run->user_id);
        $this->assertSame('user', $run->actor_type);
    }

    /** @test */
    public function it_contains_database_failures_in_both_start_and_finish(): void
    {
        $recorder = app(OperationRunRecorder::class);
        $context = $recorder->start('postal_codes.import');

        config([
            'database.default' => 'unavailable',
            'database.connections.unavailable' => [
                'driver' => 'mysql', 'host' => 'invalid.invalid', 'database' => 'none',
                'username' => 'none', 'password' => 'none',
            ],
        ]);
        DB::purge('unavailable');

        $this->assertNull($recorder->start('regions.valtera_import')->run);
        $recorder->complete($context, ['inserted' => 1]);
        $recorder->fail($context, new \RuntimeException('business failure'));
    }
}
