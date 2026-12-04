<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up()
    {
        if (!Schema::hasColumn('vendor_evaluation_flows', 'name')) {
            Schema::table('vendor_evaluation_flows', function (Blueprint $table) {
                $table->string('name')->nullable();
            });
        }
        DB::statement('ALTER TABLE vendor_evaluation_flows MODIFY office_id BIGINT UNSIGNED NULL, MODIFY department_id BIGINT UNSIGNED NULL');
        foreach (DB::table('vendor_evaluation_flows')->get() as $flow) {
            $office = DB::table('master_offices')->where('id', $flow->office_id)->value('name');
            $department = DB::table('master_departments')->where('id', $flow->department_id)->value('name');
            DB::table('vendor_evaluation_flows')->where('id', $flow->id)->update(['name' => trim($department.' '.$office) ?: 'Evaluasi vendor #'.$flow->id]);
        }
    }
    public function down()
    {
        Schema::table('vendor_evaluation_flows', function (Blueprint $table) {
            $table->dropColumn('name');
        });
    }
};
