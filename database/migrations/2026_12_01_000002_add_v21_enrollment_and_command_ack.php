<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_sessions', function (Blueprint $t) {
            $t->string('protocol', 16)->nullable();
            $t->timestamp('enrolled_until')->nullable();
        });
        Schema::create('v21_session_replies', function (Blueprint $t) {
            $t->id();
            $t->foreignId('device_id')->constrained()->cascadeOnDelete();
            $t->foreignId('coop_id')->constrained()->cascadeOnDelete();
            $t->uuid('boot_id');
            $t->uuid('hello_message_id')->unique();
            $t->timestamp('hello_sent_at');
            $t->json('payload');
            $t->string('payload_hash', 64);
            $t->unsignedInteger('attempts')->default(0);
            $t->string('status', 16);
            $t->timestamp('expires_at');
            $t->timestamps();
        });
        Schema::create('v21_command_acks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('device_id')->constrained()->cascadeOnDelete();
            $t->foreignId('coop_id')->constrained()->cascadeOnDelete();
            $t->uuid('boot_id');
            $t->uuid('request_id');
            $t->unsignedInteger('config_version');
            $t->string('status', 16);
            $t->string('reason')->nullable();
            $t->boolean('desired_state');
            $t->boolean('gpio_state')->nullable();
            $t->timestamp('sent_at');
            $t->timestamp('expires_at');
            $t->timestamps();
            $t->unique(['device_id', 'request_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v21_command_acks');
        Schema::dropIfExists('v21_session_replies');
        Schema::table('v2_sessions', fn (Blueprint $t) => $t->dropColumn(['protocol', 'enrolled_until']));
    }
};
