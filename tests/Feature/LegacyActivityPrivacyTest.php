<?php

namespace Tests\Feature;

use App\Helpers\UserActivityLogger;
use App\Models\ActivityLogs;
use App\Models\CompanyBank;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LegacyActivityPrivacyTest extends TestCase
{
    /** @test */
    public function observed_bank_changes_are_redacted_without_mutating_business_data(): void
    {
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

        try {
            $bank = CompanyBank::create(['name' => 'Bank A', 'account_number' => 'bank-before-secret']);
            $bank->update(['name' => 'Bank B', 'account_number' => 'bank-after-secret']);
            $logs = ActivityLogs::all();
            $this->assertCount(2, $logs);
            $encoded = $logs->toJson();
            $this->assertStringNotContainsString('bank-before-secret', $encoded);
            $this->assertStringNotContainsString('bank-after-secret', $encoded);
            $this->assertStringContainsString('Bank B', $encoded);
            $this->assertNull($logs->last()->ip_address);
            $this->assertSame('bank-after-secret', $bank->fresh()->account_number);
        } finally {
            UserActivityLogger::reset();
        }
    }
}
