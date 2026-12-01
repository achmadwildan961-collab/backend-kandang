<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('v2_configurations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('coop_id')->constrained()->cascadeOnDelete();
            $t->foreignId('device_id')->unique()->constrained()->cascadeOnDelete();
            $t->unsignedInteger('config_version');
            $t->json('payload');
            $t->timestamps();
        });
        Schema::create('v2_deliveries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('coop_id')->constrained()->cascadeOnDelete();
            $t->foreignId('device_id')->constrained()->cascadeOnDelete();
            $t->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('kind', 20);
            $t->uuid('message_id')->unique();
            $t->unsignedInteger('config_version')->nullable();
            $t->uuid('boot_id')->nullable();
            $t->json('payload');
            $t->string('payload_hash', 64);
            $t->string('status', 24);
            $t->string('reason')->nullable();
            $t->unsignedInteger('attempts')->default(0);
            $t->timestamp('expires_at');
            $t->timestamp('next_attempt_at')->nullable();
            $t->uuid('lease_token')->nullable();
            $t->timestamp('lease_until')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamp('acknowledged_at')->nullable();
            $t->timestamp('applied_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'next_attempt_at']);
            $t->index(['coop_id', 'device_id', 'kind']);
        });
        Schema::create('v2_sessions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('coop_id')->constrained()->cascadeOnDelete();
            $t->foreignId('device_id')->constrained()->cascadeOnDelete();
            $t->uuid('boot_id');
            $t->boolean('current');
            $t->unsignedInteger('last_sequence')->default(0);
            $t->timestamp('last_feedback_at')->nullable();
            $t->timestamps();
            $t->unique(['device_id', 'boot_id']);
        });
        Schema::create('v2_receipts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('device_id')->constrained()->cascadeOnDelete();
            $t->uuid('message_id');
            $t->string('payload_hash', 64);
            $t->timestamp('created_at');
            $t->unique(['device_id', 'message_id']);
        });
        Schema::create('v2_reports', function (Blueprint $t) {
            $t->id();
            $t->foreignId('coop_id')->constrained()->cascadeOnDelete();
            $t->foreignId('device_id')->unique()->constrained()->cascadeOnDelete();
            $t->uuid('boot_id');
            $t->unsignedInteger('config_version');
            $t->unsignedInteger('sequence');
            $t->json('states');
            $t->timestamp('reported_at');
            $t->timestamps();
        });
        Schema::create('v2_alert_states', function (Blueprint $t) {
            $t->id();
            $t->foreignId('coop_id')->constrained()->cascadeOnDelete();
            $t->string('signal', 100);
            $t->string('state', 20)->default('normal');
            $t->string('candidate', 20)->nullable();
            $t->timestamp('candidate_since')->nullable();
            $t->timestamp('last_sample_at')->nullable();
            $t->timestamp('last_event_at')->nullable();
            $t->timestamps();
            $t->unique(['coop_id', 'signal']);
        });
    }

    public function down(): void
    {
        foreach (['v2_alert_states', 'v2_reports', 'v2_receipts', 'v2_sessions', 'v2_deliveries', 'v2_configurations'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
