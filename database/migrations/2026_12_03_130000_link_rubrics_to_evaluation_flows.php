<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up()
    {
        Schema::table('vendor_rubrics', function (Blueprint $table) {
            $table->foreignId('approval_flow_id')->nullable()->constrained('vendor_evaluation_flows');
        });
    }

    public function down()
    {
        Schema::table('vendor_rubrics', function (Blueprint $table) {
            $table->dropForeign(['approval_flow_id']);
            $table->dropColumn('approval_flow_id');
        });
    }
};
