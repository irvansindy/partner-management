<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up() { Schema::table('vendor_rubrics',function(Blueprint $t) {
        $t->unsignedBigInteger('office_id')->nullable()->index();
        $t->unsignedBigInteger('department_id')->nullable()->index();
        $t->string('department_name')->nullable();
    }); }
    public function down() { Schema::table('vendor_rubrics',fn(Blueprint $t) => $t->dropColumn(['office_id','department_id','department_name'])); }
};
