<?php

namespace App\Services\Integration\V2;

use App\Models\Coop;
use App\Models\Device;
use App\Services\EventRecorder;
use App\Services\Integration\IntegrationPolicy;
use App\Services\SensorAggregationService;
use Illuminate\Support\Facades\DB;

class Alerts
{
    public function evaluate(Coop $coop): void
    {
        if (config('integration_v2.notifications_enabled') !== true
            || ! DB::table('v2_configurations')->where('coop_id', $coop->id)->exists()) {
            return;
        }
        DB::transaction(function () use ($coop) {
            Coop::whereKey($coop->id)->lockForUpdate()->firstOrFail();
            $snapshot = app(SensorAggregationService::class)->latest($coop);
            $configured = DB::table('v2_configurations')->where('coop_id', $coop->id)->pluck('device_id')->all();
            foreach ($coop->devices()->get() as $device) {
                $base = ['profile' => 'broiler_100g_demo_no_animals', 'measurement_origin' => 'sensor',
                    'source' => 'v2_device', 'device_id' => $device->id, 'physical_verified' => false];
                $this->observe($coop, "device:{$device->id}:offline", IntegrationPolicy::online($device) ? 'normal' : 'warning', now(), 0, $base);
                if ($device->type === 'nodemcu_esp8266') {
                    $fresh = true;
                    foreach (['outdoor_temperature_verified', 'outdoor_humidity_verified', 'outdoor_light_lux'] as $channel) {
                        $metric = $snapshot[$channel];
                        $fresh = $fresh && $metric['status'] === 'fresh' && $metric['device_id'] === $device->id
                            && $metric['recorded_at'] && Boundary::time($metric['recorded_at'])->gt(now()->subSeconds(30));
                    }
                    $this->observe($coop, "device:{$device->id}:telemetry", $fresh ? 'normal' : 'warning', now(), 0,
                        $base + ['reason' => 'missing_stale_invalid_or_unverified']);
                }
                if (! in_array($device->id, $configured, true) || $device->type !== 'esp32') {
                    continue;
                }
                $temperature = $snapshot['indoor_temperature'];
                $humidity = $snapshot['indoor_humidity_aggregate'];
                $validTemp = $this->freshAggregate($temperature) && count($temperature['sensors']) === 5;
                foreach ($temperature['sensors'] as $sensor) {
                    $validTemp = $validTemp && $sensor['device_id'] === $device->id && $sensor['batch_key'] !== null;
                }
                $validHumidity = $this->freshAggregate($humidity) && $humidity['five_sensor_verified'] && $humidity['device_id'] === $device->id;
                $this->observe($coop, "device:{$device->id}:telemetry", $validTemp && $validHumidity ? 'normal' : 'warning', now(), 0,
                    $base + ['reason' => 'missing_stale_invalid_or_partial']);
                $this->metric($coop, "device:{$device->id}:temperature", 'temperature', $temperature['average'], $temperature['recorded_at'], $validTemp,
                    array_replace($base, ['source' => 'indoor', 'unit' => 'celsius']));
                $this->metric($coop, "device:{$device->id}:humidity", 'humidity', $humidity['average'], $humidity['recorded_at'], $validHumidity,
                    array_replace($base, ['source' => 'humidity', 'unit' => 'percent']));
                $monitor = app(Monitor::class)->device($device);
                $unknown = count(array_filter($monitor['actuators'], fn ($s) => $s['gpio_reported'] === null)) > 0;
                $this->observe($coop, "device:{$device->id}:actuator_unknown", $unknown ? 'warning' : 'normal', now(), 0, $base);
                $config = app(Configuration::class)->current($device);
                $delivery = DB::table('v2_deliveries')->where('message_id', $config['message_id'])->first();
                $failed = $delivery && ($delivery->status === 'failed' || Boundary::time($delivery->expires_at)->lte(now()));
                $timeout = $delivery && ! in_array($delivery->status, ['applied', 'blocked'], true)
                    && $delivery->published_at && Boundary::time($delivery->published_at)->lte(now()->subSeconds(config('integration_v2.ack_seconds')));
                $this->observe($coop, "device:{$device->id}:configuration_failed", $failed ? 'warning' : 'normal', now(), 0,
                    $base + ['reason' => $delivery?->reason, 'config_version' => $config['config_version']]);
                $this->observe($coop, "device:{$device->id}:ack_timeout", $timeout ? 'warning' : 'normal', now(), 0,
                    $base + ['config_version' => $config['config_version']]);
            }
        }, 3);
    }

    /** Test-only injection, separate from real MQTT telemetry/ADC; no public ingestion API. */
    public function simulatedGas(Coop $coop, Device $device, array $sample): void
    {
        Boundary::require(Boundary::simulation() && $device->coop_id === $coop->id && $device->type === 'esp32'
            && ($sample['source'] ?? null) === 'simulated_nh3_ppm' && ($sample['unit'] ?? null) === 'ppm'
            && isset($sample['value'], $sample['recorded_at']) && (is_int($sample['value']) || is_float($sample['value']))
            && is_finite((float) $sample['value']) && $sample['value'] >= 0 && $sample['value'] <= 500, 'Explicit simulated NH3 sample required.');
        $time = Boundary::time($sample['recorded_at']);
        Boundary::require($time->lte(now()) && $time->gt(now()->subSeconds(30)), 'Simulated sample stale/future.');
        $this->metric($coop, "device:{$device->id}:simulated_nh3", 'gas', $sample['value'], $time, true,
            ['source' => 'gas', 'measurement_origin' => 'simulation', 'measurement_source' => 'simulated_nh3_ppm',
                'unit' => 'ppm', 'device_id' => $device->id, 'profile' => 'broiler_100g_demo_no_animals', 'physical_verified' => false]);
    }

    private function freshAggregate(array $metric): bool
    {
        return $metric['complete'] && $metric['average'] !== null && is_finite((float) $metric['average'])
            && $metric['recorded_at'] && Boundary::time($metric['recorded_at'])->lte(now())
            && Boundary::time($metric['recorded_at'])->gt(now()->subSeconds(30));
    }

    private function metric(Coop $coop, string $signal, string $kind, $value, $at, bool $valid, array $metadata): void
    {
        $active = DB::table('v2_alert_states')->where('coop_id', $coop->id)->where('signal', $signal)->value('state') ?? 'normal';
        $condition = 'normal';
        if ($valid) {
            $condition = match ($kind) {
                'temperature' => $value <= 25 ? 'low_critical' : ($value >= 31 ? 'high_critical'
                    : ($value <= 26.5 ? 'low_warning' : ($value >= 29.5 ? 'high_warning' : ($value >= 27 && $value <= 29 ? 'normal' : $active)))),
                'humidity' => $value < 45 ? 'low_warning' : ($value > 70 ? 'high_warning' : ($value >= 47 && $value <= 68 ? 'normal' : $active)),
                'gas' => $value >= 15 ? 'critical' : ($value >= 10 ? 'warning' : ($value <= 8 ? 'normal' : $active)),
            };
        }
        $hold = str_contains($condition, 'critical') ? ($kind === 'temperature' ? 1 : 0)
            : ($kind === 'gas' && $condition !== 'normal' ? 0 : 30);
        $this->observe($coop, $signal, $condition, $at, $hold, $metadata + ['value' => $value], $valid);
    }

    private function observe(Coop $coop, string $signal, string $condition, $sampleAt, int $hold, array $metadata, bool $valid = true): void
    {
        DB::transaction(function () use ($coop, $signal, $condition, $sampleAt, $hold, $metadata, $valid) {
            Coop::whereKey($coop->id)->lockForUpdate()->firstOrFail();
            $key = ['coop_id' => $coop->id, 'signal' => $signal];
            $row = DB::table('v2_alert_states')->where($key)->first();
            if (! $row) {
                DB::table('v2_alert_states')->insert($key + ['state' => 'normal', 'created_at' => now(), 'updated_at' => now()]);
                $row = DB::table('v2_alert_states')->where($key)->first();
            }
            if (! $valid || ! $sampleAt) {
                DB::table('v2_alert_states')->where($key)->update(['candidate' => null, 'candidate_since' => null, 'updated_at' => now()]);

                return; // Invalid input cannot recover an active alarm.
            }
            $sample = Boundary::time($sampleAt);
            if ($row->last_sample_at && $sample->lte(Boundary::time($row->last_sample_at))) {
                return; // Re-reading one sample cannot satisfy a sustained condition.
            }
            $continuous = $row->last_sample_at && $sample->timestamp - Boundary::time($row->last_sample_at)->timestamp <= 30;
            $since = $continuous && $row->candidate === $condition && $row->candidate_since ? Boundary::time($row->candidate_since) : $sample;
            $updates = ['candidate' => $condition, 'candidate_since' => $since, 'last_sample_at' => $sample, 'updated_at' => now()];
            $elapsed = $sample->timestamp - $since->timestamp;
            $criticalEscalation = str_contains($condition, 'critical') && ! str_contains($row->state, 'critical');
            $cooldown = ! $row->last_event_at || Boundary::time($row->last_event_at)->lte(now()->subSeconds(config('integration_v2.cooldown_seconds')));
            if ($condition !== $row->state && $elapsed >= $hold && ($condition === 'normal' || $criticalEscalation || $cooldown)) {
                $recovery = $condition === 'normal';
                $severity = $recovery ? 'info' : (str_contains($condition, 'critical') ? 'critical' : 'warning');
                $label = $metadata['measurement_origin'] === 'simulation' ? '[SIMULASI] ' : '';
                app(EventRecorder::class)->record($coop, 'phase8_4_v2_'.($recovery ? 'recovery' : 'abnormal'), $severity,
                    $label.($recovery ? 'Kondisi pulih' : 'Kondisi abnormal'), "$label$signal: {$row->state} -> $condition",
                    $metadata + ['signal' => $signal, 'previous_state' => $row->state, 'state' => $condition,
                        'sample_at' => $sample->toISOString(), 'demo_profile' => true], $metadata['device_id']);
                $updates['state'] = $condition;
                $updates['last_event_at'] = now();
            }
            DB::table('v2_alert_states')->where($key)->update($updates);
        }, 3);
    }
}
