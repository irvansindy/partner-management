<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up()
    {
        Schema::create('vendor_evaluation_flows', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('office_id');
            $t->unsignedBigInteger('department_id');
            $t->json('reviewers');
            $t->unique(['office_id','department_id']);
        });
        Schema::create('vendor_evaluation_forms', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('vendor_id');
            $t->unsignedBigInteger('created_by');
            $t->foreignId('rubric_id')->constrained('vendor_rubrics');
            $t->date('period_start');
            $t->date('period_end');
            $t->string('stage');
            $t->timestamps();
        });
        Schema::create('vendor_evaluation_reviews', function (Blueprint $t) {
            $t->id();
            $t->foreignId('form_id')->constrained('vendor_evaluation_forms');
            $t->unsignedBigInteger('user_id')->index();
            $t->string('stage');
            $t->string('decision')->nullable();
            $t->json('answers')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->unique(['form_id','user_id']);
        });
    }
    public function down()
    {
        Schema::dropIfExists('vendor_evaluation_reviews');
        Schema::dropIfExists('vendor_evaluation_forms');
        Schema::dropIfExists('vendor_evaluation_flows');
    }
};
