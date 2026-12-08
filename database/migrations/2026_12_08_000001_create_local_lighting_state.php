<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_deliveries', fn (Blueprint $t) => $t->unsignedTinyInteger('requested_ttl_seconds')->nullable());
        Schema::create('local_lighting_states', function (Blueprint $t) {
            $t->id();
            $t->foreignId('coop_id')->constrained()->cascadeOnDelete();
            $t->foreignId('device_id')->unique()->constrained()->cascadeOnDelete();
            $t->unsignedInteger('lighting_revision')->default(1);
            $t->string('requested_mode', 10)->default('auto');
            $t->uuid('mode_request_id')->nullable();
            $t->uuid('boot_id');
            $t->timestamp('lease_expires_at')->nullable();
            $t->json('report')->nullable();
            $t->timestamps();
        });
        Schema::create('local_lighting_acks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('coop_id')->constrained()->cascadeOnDelete();
            $t->foreignId('device_id')->constrained()->cascadeOnDelete();
            $t->uuid('request_id')->unique();
            $t->json('payload');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('local_lighting_acks');
        Schema::dropIfExists('local_lighting_states');
        Schema::table('v2_deliveries', fn (Blueprint $t) => $t->dropColumn('requested_ttl_seconds'));
    }
};
