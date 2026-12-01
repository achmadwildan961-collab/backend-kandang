<?php

namespace App\Services\Integration\V2;

use App\Models\Coop;
use Illuminate\Support\Facades\DB;

class Sweep
{
    public function run(): void
    {
        if (! Boundary::canPublish() && config('integration_v2.notifications_enabled') !== true) {
            return;
        }
        app(Dispatcher::class)->run();
        foreach (Coop::whereIn('id', DB::table('v2_configurations')->select('coop_id'))->cursor() as $coop) {
            app(Alerts::class)->evaluate($coop);
            if (! Boundary::canPublish()) {
                continue;
            }
            foreach ($coop->devices()->get() as $device) {
                try {
                    if ($device->type === 'esp32') {
                        app(Lighting::class)->automatic($device);
                    } elseif ($device->type === 'nodemcu_esp8266') {
                        app(Display::class)->stage($device);
                    }
                } catch (\InvalidArgumentException $e) {
                    // Not ready/expired/unavailable: no command. Monitoring exposes the fault.
                }
            }
        }
    }
}
