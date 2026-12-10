<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up() { Schema::table('vendor_evaluation_forms', fn(Blueprint $t) => $t->boolean('is_simulation')->default(false)); }
    public function down() { Schema::table('vendor_evaluation_forms', fn(Blueprint $t) => $t->dropColumn('is_simulation')); }
};
