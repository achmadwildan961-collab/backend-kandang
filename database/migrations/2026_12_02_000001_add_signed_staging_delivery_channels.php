<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['v2_deliveries', 'v21_session_replies'] as $name) {
            Schema::table($name, function (Blueprint $t) {
                $t->string('transport_channel', 24)->default('simulation');
            });
        }
        Schema::table('v21_session_replies', function (Blueprint $t) {
            $t->uuid('lease_token')->nullable();
            $t->timestamp('lease_until')->nullable();
            $t->timestamp('next_attempt_at')->nullable();
            $t->string('reason', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('v21_session_replies', fn (Blueprint $t) => $t->dropColumn(['lease_token', 'lease_until', 'next_attempt_at', 'reason']));
        foreach (['v2_deliveries', 'v21_session_replies'] as $name) {
            Schema::table($name, fn (Blueprint $t) => $t->dropColumn('transport_channel'));
        }
    }
};
