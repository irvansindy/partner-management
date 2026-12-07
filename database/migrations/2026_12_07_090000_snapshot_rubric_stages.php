<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up() { Schema::table('vendor_rubrics', function (Blueprint $table) { $table->json('approval_stages')->nullable(); }); }
    public function down() { Schema::table('vendor_rubrics', function (Blueprint $table) { $table->dropColumn('approval_stages'); }); }
};
