<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bench_calibration_revisions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('coop_id')->constrained()->cascadeOnDelete();
            $t->foreignId('device_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('revision');
            $t->json('configuration');
            $t->foreignId('confirmed_by')->constrained('users');
            $t->timestamp('created_at');
            $t->unique(['coop_id', 'revision']);
        });
        Schema::create('bench_control_states', function (Blueprint $t) {
            $t->foreignId('coop_id')->primary()->constrained()->cascadeOnDelete();
            $t->json('state');
            $t->timestamp('updated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bench_control_states');
        Schema::dropIfExists('bench_calibration_revisions');
    }
};
