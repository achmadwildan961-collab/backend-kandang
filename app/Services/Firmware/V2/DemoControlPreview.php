<?php

namespace App\Services\Firmware\V2;

use InvalidArgumentException;

/** Pure reference model for Phase A. Never bound to ControlEngine or a transport. */
class DemoControlPreview
{
    private const UNKNOWN = ['heater' => null, 'light' => null, 'cooling_fan' => null, 'exhaust_fan' => null];

    // Identities are trusted simulation context, not proof of registry/ACL authentication.
    public function __construct(private int $coop, private string $indoor, private string $outdoor) {}

    public function evaluate(array $config, array $input, array $previous = [], ?array $manual = null, bool $authorizedAdmin = false): array
    {
        $states = self::UNKNOWN;
        $faults = [];
        $now = $input['now'] ?? null;
        $boot = $input['boot_id'] ?? null;
        $contract = new Contract;
        try {
            if (! is_int($now) || ! is_string($boot) || ! preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $boot)
                || ($input['online'] ?? false) !== true) {
                throw new InvalidArgumentException('Offline or invalid runtime context.');
            }
            $contract->configuration($config, $now, $this->coop, $this->indoor, $previous['configuration'] ?? null);
        } catch (InvalidArgumentException $e) {
            // Retain the trusted version watermark through faults; clear demand memory.
            return $this->result($states, [$e->getMessage()], array_intersect_key($previous, ['configuration' => true, 'sample_times' => true]));
        }
        $s = $config['settings'];
        $ttl = $s['freshness_seconds'];
        $sampleTimes = $previous['sample_times'] ?? [];
        $old = self::UNKNOWN;
        if (($previous['boot_id'] ?? null) === $boot && ($previous['configuration']['payload_hash'] ?? null) === $config['payload_hash']
            && is_int($previous['evaluated_at'] ?? null) && $previous['evaluated_at'] <= $now && $now < $previous['evaluated_at'] + $ttl) {
            foreach ($old as $key => $_) {
                $old[$key] = is_bool($previous['states'][$key] ?? null) ? $previous['states'][$key] : null;
            }
        }
        $average = $this->average($input['temperatures'] ?? [], $now, $ttl, $sampleTimes['temperature'] ?? null);
        if ($average !== null) {
            $sampleTimes['temperature'] = $input['temperatures'][0]['recorded_at'];
            $states['heater'] = $average <= $s['heater_on'] ? true : ($average >= $s['heater_off'] ? false : $old['heater']);
            $states['cooling_fan'] = $average >= $s['cooling_on'] ? true : ($average <= $s['cooling_off'] ? false : $old['cooling_fan']);
            if ($states['heater'] === true && $states['cooling_fan'] === true) {
                $states['heater'] = $states['cooling_fan'] = null;
                $faults[] = 'thermal_interlock';
            }
        } else {
            $faults[] = 'invalid_temperature_batch';
        }
        $gas = $input['simulated_nh3'] ?? [];
        if ($this->sample($gas, $this->indoor, 'ppm', 0, 1000, $now, $ttl, $sampleTimes['gas'] ?? null) && ($gas['source'] ?? null) === 'simulated_nh3_ppm') {
            $sampleTimes['gas'] = $gas['recorded_at'];
            $states['exhaust_fan'] = $gas['value'] >= $s['max_gas_simulated'] ? true
                : ($gas['value'] <= $s['exhaust_off_simulated'] ? false : $old['exhaust_fan']);
        } else {
            $faults[] = 'invalid_simulated_gas';
        }
        if ($s['lighting_mode'] === 'manual') {
            try {
                if ($manual === null) {
                    throw new InvalidArgumentException('Manual command missing.');
                }
                $states['light'] = $contract->manualLight($manual, $config, $now, $boot, $authorizedAdmin);
            } catch (InvalidArgumentException) {
                $faults[] = 'invalid_manual_command';
            }
        } else {
            $light = $input['light'] ?? [];
            if ($this->sample($light, $this->outdoor, 'lux', 0, 65535, $now, $ttl, $sampleTimes['light'] ?? null)
                && ($light['source'] ?? null) === 'BH1750' && ($light['measurement_version'] ?? null) === 'bh1750_lux_v1') {
                $sampleTimes['light'] = $light['recorded_at'];
                $states['light'] = $light['value'] < $s['min_lux'] ? true
                    : ($light['value'] > $s['max_lux'] ? false : $old['light']);
            } else {
                $faults[] = 'invalid_outdoor_lux';
            }
        }

        return $this->result($states, $faults, ['boot_id' => $boot, 'configuration' => $config,
            'evaluated_at' => $now, 'states' => $states, 'sample_times' => $sampleTimes]);
    }

    private function average(mixed $readings, int $now, int $ttl, ?int $watermark): ?float
    {
        if (! is_array($readings) || count($readings) !== 5 || ! array_is_list($readings)) {
            return null;
        }
        $ids = [];
        $sum = 0.0;
        foreach ($readings as $reading) {
            if (! is_array($reading) || ! $this->sample($reading, $this->indoor, 'celsius', -40, 80, $now, $ttl, $watermark)
                || ! is_string($reading['sensor_identifier'] ?? null)
                || ! preg_match('/\Aindoor_dht22_[1-5]\z/', $reading['sensor_identifier'])
                || isset($ids[$reading['sensor_identifier']])
                || ! is_string($reading['batch_key'] ?? null) || $reading['batch_key'] === ''
                || $reading['batch_key'] !== ($readings[0]['batch_key'] ?? null)
                || $reading['recorded_at'] !== ($readings[0]['recorded_at'] ?? null)) {
                return null;
            }
            $ids[$reading['sensor_identifier']] = true;
            $sum += $reading['value'];
        }

        return $sum / 5;
    }

    private function sample(mixed $sample, string $device, string $unit, float $min, float $max, int $now, int $ttl, ?int $watermark): bool
    {
        if (! is_array($sample)) {
            return false;
        }
        $value = $sample['value'] ?? null;

        return (is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= $min && $value <= $max
            && ($sample['coop_id'] ?? null) === $this->coop && ($sample['device_identifier'] ?? null) === $device
            && ($sample['unit'] ?? null) === $unit && is_int($sample['recorded_at'] ?? null)
            && ($watermark === null || $sample['recorded_at'] >= $watermark)
            && $sample['recorded_at'] <= $now && $now < $sample['recorded_at'] + $ttl;
    }

    private function result(array $states, array $faults, array $memory): array
    {
        return ['demand' => $states, 'faults' => $faults, 'memory' => $memory, 'demo_only' => true,
            'automation_enabled' => false, 'physical_commands_enabled' => false, 'actuator_commands' => null,
            'reported_states' => self::UNKNOWN, 'physical_verified' => false];
    }
}
