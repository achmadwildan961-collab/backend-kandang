<?php

namespace App\Services\Mqtt;

use App\Models\Coop;
use App\Models\Device;
use App\Services\AlertEvaluationService;
use App\Services\HumidityContract;
use App\Services\Integration\V2\Alerts;
use App\Services\LightingContract;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class TelemetryIngestor
{
    public function __construct(private DeviceResolver $devices, private PayloadValidator $validator, private AlertEvaluationService $alerts) {}

    public function ingest(string $topic, string $payload, bool $retained = false): string
    {
        $started = hrtime(true);
        $received = now()->toISOString();
        $outcome = 'error';
        try {
            return $outcome = $this->ingestTransaction($topic, $payload, $retained);
        } finally {
            if (config('monitoring.timing_diagnostics')) {
                Log::info('MQTT ingestion timing.', ['outcome' => $outcome, 'duration_ms' => round((hrtime(true) - $started) / 1e6, 3),
                    'received_at' => $received, 'transaction_returned_at' => now()->toISOString(), 'outer_transaction_level' => DB::transactionLevel()]);
            }
        }
    }

    private function ingestTransaction(string $topic, string $payload, bool $retained): string
    {
        // Retained snapshots must never impersonate a current heartbeat on reconnect.
        if ($retained) {
            throw new InvalidArgumentException('Retained messages are not accepted.');
        }
        [$device, $kind] = $this->devices->resolve($topic);
        $data = $this->validator->validate($payload, $kind);
        $mapping = config('mqtt.device_sensors');
        if (! is_array($mapping)) {
            throw new InvalidArgumentException('Invalid device sensor mapping configuration.');
        }
        if ($kind === 'telemetry' && $mapping !== []) {
            $allowed = $mapping[$device->device_identifier] ?? null;
            if (! is_array($allowed) || array_diff(array_column($data['readings'], 'sensor_identifier'), $allowed)) {
                throw new InvalidArgumentException('Sensor not assigned to this registered device.');
            }
        }
        $key = hash('sha256', $data['message_id']);
        $hash = hash('sha256', $topic."\n".$payload);

        return DB::transaction(function () use ($device, $kind, $data, $key, $hash) {
            // Same lock order as HTTP settings/device updates and alert evaluation.
            $coop = Coop::whereKey($device->coop_id)->lockForUpdate()->firstOrFail();
            $locked = Device::whereKey($device->id)->lockForUpdate()->firstOrFail();
            if ($locked->coop_id !== $coop->id || $locked->device_identifier !== $device->device_identifier) {
                throw new InvalidArgumentException('Device mapping changed.');
            }
            $receipt = DB::table('mqtt_receipts')->where('device_id', $locked->id)->where('message_key', $key)->first();
            if ($receipt) {
                if ($receipt->payload_hash !== $hash) {
                    throw new InvalidArgumentException('Message ID reused with different content.');
                }

                return 'duplicate';
            }
            if ($kind === 'telemetry') {
                foreach ($data['readings'] as &$reading) {
                    $reading['measurement_version'] = null;
                    $sensorId = $reading['sensor_identifier'];
                    if (in_array($sensorId, HumidityContract::indoorIdentifiers(), true) && ! HumidityContract::accepts($locked, $sensorId)) {
                        throw new InvalidArgumentException('DHT22 humidity is not explicitly assigned to this registered Indoor ESP32.');
                    }
                    if (HumidityContract::accepts($locked, $sensorId)) {
                        $reading['measurement_version'] = HumidityContract::version($sensorId);
                    }
                    if ($reading['sensor_identifier'] === 'outdoor_light_lux') {
                        if (! LightingContract::acceptsBh1750($locked)) {
                            throw new InvalidArgumentException('BH1750 lux is not assigned to this verified Outdoor NodeMCU.');
                        }
                        $reading['measurement_version'] = LightingContract::BH1750_MEASUREMENT_VERSION;
                    }
                    if ($reading['sensor_identifier'] === 'outdoor_light_adc') {
                        if (! LightingContract::accepts($locked)) {
                            throw new InvalidArgumentException('LDR is not assigned to this verified device.');
                        }
                        $reading['measurement_version'] = config('lighting.measurement_version');
                    }
                }
                unset($reading);
                $timestamp = $data['sent_at']->format('Y-m-d H:i:s.u');
                // Partial batches are diagnostic; never overwrite an existing sample.
                if ($coop->readings()->where('recorded_at', $timestamp)->whereIn('sensor_identifier', array_column($data['readings'], 'sensor_identifier'))->exists()) {
                    throw new InvalidArgumentException('Sensor timestamp already exists.');
                }
                $rows = array_map(fn ($r) => $r + ['device_id' => $locked->id, 'coop_id' => $coop->id, 'recorded_at' => $timestamp, 'batch_key' => $key], $data['readings']);
                DB::table('sensor_readings')->insert($rows);
            }
            $previousSent = DB::table('mqtt_receipts')->where('device_id', $locked->id)->max('sent_at');
            DB::table('mqtt_receipts')->insert(['device_id' => $locked->id, 'message_id' => $data['message_id'], 'message_key' => $key, 'payload_hash' => $hash, 'received_at' => now()->format('Y-m-d H:i:s.u'), 'sent_at' => $data['sent_at']->format('Y-m-d H:i:s.u')]);
            // Use sample time (capped at receipt time), not arrival time: queued old
            // messages cannot make an offline device appear freshly connected.
            $seen = $data['sent_at']->min(now());
            if ((! $previousSent || $data['sent_at']->gt($previousSent)) && (! $locked->last_seen_at || $seen->gte($locked->last_seen_at))) {
                $fresh = $seen->gte(now()->subSeconds(max(1, config('mqtt.offline_after_seconds'))));
                $locked->update(['last_seen_at' => $seen, 'connection_status' => $fresh ? ($data['status'] ?? 'online') : 'offline']);
            }
            $this->alerts->evaluate($coop, evaluateSensors: $kind === 'telemetry');
            if (config('integration_v2.notifications_enabled') === true) {
                app(Alerts::class)->evaluate($coop);
            }

            return 'accepted';
        }, 3);
    }
}
