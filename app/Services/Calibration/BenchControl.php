<?php

namespace App\Services\Calibration;

use App\Models\Coop;
use App\Models\User;
use App\Services\EventRecorder;
use App\Services\Integration\Live\Preflight;
use App\Services\Integration\V2\Boundary;
use App\Services\Integration\V2\Configuration;
use App\Services\Integration\V2\Monitor;
use App\Services\LuxLightingSettings;
use App\Services\SensorAggregationService;
use App\Services\SensorCatalog;
use Illuminate\Support\Facades\DB;

class BenchControl
{
    public function evaluate(Coop $coop): ?array
    {
        $configuration = app(BenchConfiguration::class);
        if ($configuration->current($coop) === null) {
            return null;
        }

        return DB::transaction(function () use ($coop, $configuration) {
            $coop = Coop::whereKey($coop->id)->lockForUpdate()->firstOrFail();
            $revision = $configuration->current($coop);
            $config = $revision['configuration'];
            $valid = $configuration->valid($config);
            $device = $coop->devices()->whereKey($revision['device_id'])->where('type', 'esp32')->first();
            $session = $device ? DB::table('v2_sessions')->where('coop_id', $coop->id)->where('device_id', $device->id)->where('current', true)->first() : null;
            try {
                $wire = $device ? app(Configuration::class)->current($device) : null;
                $monitor = $device ? app(Monitor::class)->device($device) : null;
            } catch (\InvalidArgumentException|\JsonException|\TypeError) {
                $wire = $monitor = null;
            }
            $safe = $valid && $config['enabled'] && $device && (int) $config['device_id'] === $device->id
                && strtotime($config['expires_at']) > now()->timestamp && $wire && strtotime($wire['expires_at']) > now()->timestamp
                && $session?->protocol === 'v2.1' && $session->enrolled_until && strtotime($session->enrolled_until) > now()->timestamp
                && $monitor['online'] && (Boundary::simulation() || Preflight::enabled())
                && DB::table('v2_deliveries')->where('coop_id', $coop->id)->where('device_id', $device->id)
                    ->where('message_id', $wire['message_id'])->where('boot_id', $session->boot_id)->where('status', 'applied')->exists();
            $snapshot = app(SensorAggregationService::class)->latest($coop);
            $allowed = $device ? config('mqtt.device_sensors.'.$device->device_identifier, []) : [];
            $allowed = is_array($allowed) ? $allowed : [];
            $temperature = $snapshot['indoor_temperature'];
            $tempValid = $temperature['complete'] && count($temperature['sensors']) === 5
                && ! array_diff(SensorCatalog::indoorIdentifiers(), $allowed);
            foreach ($temperature['sensors'] as $sensor) {
                $tempValid = $tempValid && $sensor['valid'] && $sensor['device_id'] === $device?->id
                    && $sensor['unit'] === 'celsius' && $this->provenance($sensor);
            }
            $temp = $this->sample($temperature['average'], $temperature['recorded_at'], $temperature['sensors'][0]['batch_key'] ?? null, $tempValid);
            $g = $snapshot['gas'];
            $gas = $this->sample($g['value'], $g['recorded_at'], $g['batch_key'],
                $g['valid'] && $g['device_id'] === $device?->id && $g['unit'] === 'adc'
                && in_array('gas_adc', $allowed, true) && $this->provenance($g));
            $l = $snapshot['outdoor_light_lux'];
            $lux = $this->sample($l['value'], $l['recorded_at'], $l['batch_key'], $l['valid'] && $this->provenance($l));
            $lighting = app(LuxLightingSettings::class)->snapshot($coop);
            $mode = $lighting['lighting_mode'] ?? ($wire['settings']['lighting_mode'] ?? null);
            $manual = null;
            $command = $device ? DB::table('v2_deliveries')->where('coop_id', $coop->id)->where('device_id', $device->id)
                ->where('kind', 'light-command')->latest('id')->first() : null;
            if ($safe && $command && $command->boot_id === $session->boot_id && $command->config_version === $wire['config_version']
                && ($wire['settings']['lighting_mode'] ?? null) === 'manual' && strtotime($command->expires_at) > now()->timestamp
                && (in_array($command->status, ['pending', 'published'], true) || ($command->status === 'blocked' && $command->reason === 'bench_policy_firmware_unsupported'))) {
                $intent = json_decode($command->payload, true);
                $actor = User::find($command->requested_by);
                if ($actor?->isAdmin() && $actor->canAccessCoop($coop) && ($intent['mode'] ?? null) === 'manual'
                    && is_bool($intent['desired_state'] ?? null) && strtotime($intent['generated_at']) <= now()->timestamp) {
                    $manual = $intent['desired_state'];
                }
            }
            $row = DB::table('bench_control_states')->where('coop_id', $coop->id)->first();
            $state = $row ? (json_decode($row->state, true) ?? []) : [];
            $eventState = $state['event_state'] ?? null; // Keep alarm identity across revision/boot; a fault is not recovery.
            $context = implode(':', [$revision['revision'], $device?->id, $session?->boot_id, $wire['config_version'] ?? 0]);
            $evaluation = app(BenchEvaluator::class)->evaluate($valid ? $config : ['min_lux' => 50, 'max_lux' => 150],
                ['context' => $context, 'safe' => (bool) $safe, 'blocked_reason' => $safe ? null : 'configuration_session_or_transport_unavailable',
                    'temperature' => $temp, 'gas' => $gas, 'lux' => $lux, 'lighting_mode' => $mode, 'manual_light' => $manual], $state, now()->timestamp);
            $next = $evaluation['result']['gas']['classification'];
            if ($next !== 'UNKNOWN' && $next !== $eventState) {
                // Reuse existing event envelopes understood by Flutter Smart Alarm, with a distinct policy/signal.
                $recovery = $next === 'LOW';
                if (! $recovery || in_array($eventState, ['MEDIUM', 'HIGH'], true)) {
                    app(EventRecorder::class)->record($coop, 'phase8_4_v2_'.($recovery ? 'recovery' : 'abnormal'),
                        $recovery ? 'info' : ($next === 'HIGH' ? 'critical' : 'warning'), 'MQ135 experimental ADC '.$next,
                        "MQ135 ADC classification: $next (experimental relative baseline; not NH3 ppm).",
                        ['source' => 'gas', 'signal' => "bench_adc:{$device->id}:gas", 'policy' => 'bench_adc_v1',
                            'unit' => 'adc', 'measurement_origin' => 'sensor', 'state' => $next, 'previous_state' => $eventState,
                            'value' => $g['value'], 'ratio' => $evaluation['result']['gas']['ratio'], 'calibration_revision' => $revision['revision'],
                            'sample_at' => $g['recorded_at'], 'physical_verified' => false], $device->id);
                }
                $eventState = $next;
            }
            $evaluation['state']['event_state'] = $eventState;
            DB::table('bench_control_states')->updateOrInsert(['coop_id' => $coop->id],
                ['state' => json_encode($evaluation['state'], JSON_THROW_ON_ERROR), 'updated_at' => now()]);

            return $evaluation['result'] + ['calibration_revision' => $revision['revision'], 'device_id' => $revision['device_id'],
                'as_of' => now()->toISOString(), 'firmware_delivery' => 'blocked_unsupported_policy'];
        }, 3);
    }

    private function provenance(array $reading): bool
    {
        return $reading['batch_key'] && $reading['device_id'] && $reading['recorded_at']
            && DB::table('mqtt_receipts')->where('device_id', $reading['device_id'])->where('message_key', $reading['batch_key'])
                ->where('sent_at', Boundary::time($reading['recorded_at'])->format('Y-m-d H:i:s.u'))->exists();
    }

    private function sample($value, ?string $time, ?string $batch, bool $valid): ?array
    {
        return $time && $batch ? ['value' => $value, 'at' => Boundary::time($time)->timestamp, 'id' => $batch, 'valid' => $valid] : null;
    }
}
