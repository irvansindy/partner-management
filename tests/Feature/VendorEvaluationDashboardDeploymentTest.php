<?php

namespace Tests\Feature;

use App\Services\VendorEvaluationDashboard;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use Tests\TestCase;

class VendorEvaluationDashboardDeploymentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:']);
        DB::purge('sqlite');
    }

    public function test_dashboard_summary_is_unavailable_before_module_migrations(): void
    {
        $this->assertNull((new VendorEvaluationDashboard())->summary());
    }

    public function test_dashboard_summary_is_unavailable_before_reporting_migrations(): void
    {
        Schema::create('vendor_evaluation_forms',function(Blueprint $table) {
            $table->id(); $table->integer('vendor_id'); $table->integer('rubric_id'); $table->string('stage'); $table->date('period_end');
        });
        Schema::create('vendor_rubrics',function(Blueprint $table) {
            $table->id(); $table->string('name'); $table->integer('version'); $table->text('criteria');
        });
        Schema::create('company_informations',function(Blueprint $table) { $table->id(); $table->string('name'); });
        Schema::create('vendor_evaluation_reviews',fn(Blueprint $table) => $table->id());
        $this->assertNull((new VendorEvaluationDashboard())->summary());
    }
}
