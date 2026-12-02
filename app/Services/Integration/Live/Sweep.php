<?php

namespace App\Services\Integration\Live;

use App\Models\Device;
use App\Services\Integration\V2\Dispatcher;
use App\Services\Integration\V2\Display;
use App\Services\Integration\V2\Lighting;
use Illuminate\Support\Facades\DB;

class Sweep
{
    public function run(bool $refreshDisplayAndLight = false): void
    {
        Preflight::check();
        if (DB::transactionLevel() !== 0) {
            return;
        }
        foreach (DB::table('v21_session_replies')->where('transport_channel', 'signed_staging')->where('status', 'pending')
            ->where(fn ($q) => $q->whereNull('lease_until')->orWhere('lease_until', '<=', now()))
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now())->orWhere('hello_sent_at', '<=', now()->subSeconds(30)))
            ->orderBy('id')->limit(1)->pluck('id') as $id) {
            app(ReadyDelivery::class)->dispatch($id);
        }
        DB::table('v2_deliveries')->where('transport_channel', 'signed_staging')
            ->whereIn('status', ['pending', 'published', 'acknowledged'])->where('expires_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('lease_until')->orWhere('lease_until', '<=', now()))
            ->update(['status' => 'expired', 'reason' => 'expired', 'lease_token' => null, 'lease_until' => null, 'updated_at' => now()]);
        app(Dispatcher::class)->run(1);
        if (! $refreshDisplayAndLight) {
            return;
        }
        foreach (Device::whereIn('device_identifier', array_keys(config('integration_live.devices')))->cursor() as $device) {
            try {
                if ($device->type === 'esp32') {
                    app(Lighting::class)->automatic($device);
                } else {
                    app(Display::class)->stage($device);
                }
            } catch (\InvalidArgumentException) {
                // Not ready/stale: no new intent. Never infer a GPIO state.
            }
        }
    }
}
