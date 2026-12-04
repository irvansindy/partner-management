<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up()
    {
        Schema::create('vendor_rubrics', function (Blueprint $table) {
            $table->id();
            $table->uuid('family');
            $table->unsignedInteger('version');
            $table->string('name');
            $table->string('area');
            $table->string('kind');
            $table->string('status')->default('draft');
            $table->json('criteria');
            $table->timestamps();
            $table->unique(['family', 'version']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('vendor_rubrics');
    }
};
