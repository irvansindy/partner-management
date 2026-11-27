<?php

namespace Tests\Feature;

use App\Helpers\UserActivityLogger;
use App\Http\Middleware\RequestIdMiddleware;
use App\Models\{ActivityLogs, CompanyBank, MasterActivityLog};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, DB, Log, Schema};
use Tests\TestCase;

class LegacyActivityResilienceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        UserActivityLogger::reset();
        foreach ([
            'master_activity_logs' => ['user_id', 'request_id', 'actor_type', 'action'],
            'activity_logs' => ['master_activity_log_id', 'user_id', 'action', 'description', 'model_type', 'model_id', 'data', 'ip_address'],
            'company_banks' => ['company_id', 'name', 'account_name', 'account_number'],
        ] as $name => $columns) {
            Schema::create($name, function (Blueprint $table) use ($columns) {
                $table->id();
                foreach ($columns as $column) {
                    $table->text($column)->nullable();
                }
                $table->timestamps();
            });
        }
    }

    protected function tearDown(): void
    {
        UserActivityLogger::reset();
        parent::tearDown();
    }

    /** @test @dataProvider failingLegacySinks */
    public function audit_failure_does_not_roll_back_the_business_write(string $failure): void
    {
        if ($failure === 'context') {
            Auth::shouldReceive('id')->andThrow(new \RuntimeException('auth unavailable'));
        } elseif ($failure === 'master_update') {
            MasterActivityLog::updating(fn () => throw new \RuntimeException('master update unavailable'));
        } else {
            Schema::drop($failure);
        }
        Log::shouldReceive('warning')->once()->andThrow(new \RuntimeException('fallback unavailable'));
        $bank = DB::transaction(fn () => CompanyBank::create(['name' => 'Business survives']));

        $this->assertSame('Business survives', $bank->fresh()->name);
        $this->assertSame(0, DB::transactionLevel());
        if ($failure !== 'master_activity_logs') {
            $this->assertSame(0, MasterActivityLog::count());
        }
        if ($failure !== 'activity_logs') {
            $this->assertSame(0, ActivityLogs::count());
        }
    }

    public static function failingLegacySinks(): array
    {
        return [['context'], ['master_activity_logs'], ['activity_logs'], ['master_update']];
    }

    /** @test */
    public function logging_can_recover_after_a_transient_failure_without_orphaned_entries(): void
    {
        $first = true;
        MasterActivityLog::updating(function () use (&$first) {
            if ($first) {
                $first = false;
                throw new \RuntimeException('temporary log failure');
            }
        });
        Log::spy();
        $bank = CompanyBank::create(['name' => 'Created despite log failure']);
        $this->assertSame(0, MasterActivityLog::count());
        $this->assertSame(0, ActivityLogs::count());

        $bank->update(['name' => 'Updated after recovery']);
        $master = MasterActivityLog::query()->sole();
        $this->assertCount(1, $master->action);
        $this->assertSame('update', $master->action[0]['type']);
        $this->assertSame(1, ActivityLogs::count());
        $this->assertSame('Updated after recovery', $bank->fresh()->name);
        Log::shouldHaveReceived('warning')->once();
    }

    /** @test */
    public function cached_master_is_not_reused_after_business_rollback(): void
    {
        DB::beginTransaction();
        CompanyBank::create(['name' => 'Rolled back']);
        DB::rollBack();

        CompanyBank::create(['name' => 'Kept']);
        $master = MasterActivityLog::query()->sole();
        $this->assertCount(1, $master->action);
        $this->assertSame($master->id, (int) ActivityLogs::query()->sole()->master_activity_log_id);
        $this->assertStringNotContainsString('Rolled back', ActivityLogs::all()->toJson());
    }

    /** @test */
    public function rolled_back_actions_are_not_added_to_a_later_master_summary(): void
    {
        $bank = CompanyBank::create(['name' => 'Original']);
        DB::beginTransaction();
        $bank->update(['name' => 'Rolled back']);
        DB::rollBack();
        $bank->refresh()->update(['name' => 'Kept']);

        $this->assertCount(2, MasterActivityLog::query()->sole()->action);
        $this->assertSame(2, ActivityLogs::count());
        $this->assertSame('Kept', $bank->fresh()->name);
    }

    /** @test @dataProvider requestReuse */
    public function each_request_has_its_own_master_and_summary(bool $reuseRequest): void
    {
        $request = Request::create('/business');
        $ids = ['066f7f8a-97f2-4a8f-8ad2-d716738e158f', '166f7f8a-97f2-4a8f-8ad2-d716738e158f'];
        foreach ($ids as $id) {
            if (!$reuseRequest) {
                $request = Request::create('/business');
            }
            $request->headers->set('X-Request-ID', $id);
            $this->app->instance('request', $request);
            (new RequestIdMiddleware())->handle($request, function () {
                CompanyBank::create(['name' => 'Business record']);
                return response('ok');
            });
        }
        $masters = MasterActivityLog::orderBy('id')->get();
        $this->assertCount(2, $masters);
        $this->assertSame($ids, $masters->pluck('request_id')->all());
        foreach ($masters as $master) {
            $this->assertCount(1, $master->action);
            $this->assertSame(1, $master->logs()->count());
        }
    }

    public static function requestReuse(): array
    {
        return [[false], [true]];
    }
}
