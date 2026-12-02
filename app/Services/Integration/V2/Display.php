<?php

namespace App\Services\Integration\V2;

use App\Models\Coop;
use App\Models\Device;
use App\Services\Integration\Live\Channel;
use App\Services\SensorAggregationService;
use Illuminate\Support\Facades\DB;

class Display
{
    public function stage(Device $outdoor): ?int
    {
        if (! Channel::enabled()) {
            return null;
        }

        return DB::transaction(function () use ($outdoor) {
            $coop = Coop::whereKey($outdoor->coop_id)->lockForUpdate()->firstOrFail();
            $locked = Device::whereKey($outdoor->id)->lockForUpdate()->firstOrFail();
            Boundary::require($locked->coop_id === $coop->id && $locked->type === 'nodemcu_esp8266', 'Outdoor scope changed.');
            $snapshot = app(SensorAggregationService::class)->latest($coop);
            $indoor = $snapshot['indoor_temperature'];
            $outside = $snapshot['outdoor_temperature_verified'];
            $indoorIds = $coop->devices()->where('type', 'esp32')->pluck('id')->all();
            $validIndoor = $indoor['complete'];
            foreach ($indoor['sensors'] as $sensor) {
                $validIndoor = $validIndoor && in_array($sensor['device_id'], $indoorIds, true) && $sensor['batch_key'] !== null;
            }
            $metric = function ($value, $time, bool $valid) {
                $fresh = $valid && $time && Boundary::time($time)->lte(now()) && Boundary::time($time)->gt(now()->subSeconds(30));

                return ['value' => $fresh ? $value : null, 'unit' => 'celsius',
                    'status' => $fresh ? 'fresh' : ($time ? 'stale' : 'missing'),
                    'recorded_at' => $time && Boundary::time($time)->lte(now()) ? Boundary::time($time)->utc()->format('Y-m-d\TH:i:s\Z') : null];
            };
            $wire = ['schema_version' => 2, 'contract' => 'phase8_4_demo_v2', 'coop_id' => $coop->id,
                'device_identifier' => $locked->device_identifier, 'kind' => 'display',
                'generated_at' => Boundary::stamp(), 'expires_at' => now()->addSeconds(30)->utc()->format('Y-m-d\TH:i:s\Z'),
                'temperatures' => ['indoor' => $metric($indoor['average'], $indoor['recorded_at'], $validIndoor),
                    'outdoor' => $metric($outside['value'], $outside['recorded_at'], $outside['valid'] && $outside['device_id'] === $locked->id)]];
            DB::table('v2_deliveries')->where('device_id', $locked->id)->where('kind', 'display')->where('status', 'pending')
                ->update(['status' => 'failed', 'reason' => 'superseded', 'updated_at' => now()]);

            return app(Configuration::class)->stage($locked, 'display', $wire);
        }, 3);
    }
}
