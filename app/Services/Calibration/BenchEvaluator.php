<?php

namespace App\Services\Calibration;

/** Backend-only bench simulation. No transport, GPIO writes or physical state inference. */
class BenchEvaluator
{
    public const PINS = ['exhaust_fan' => 27, 'heater' => 25, 'cooling_fan' => 26, 'light' => 32];

    public function evaluate(array $config, array $input, array $state, int $now): array
    {
        $context = $input['context'];
        if (($state['context'] ?? null) !== $context || ($state['evaluated_at'] ?? 0) > $now) {
            $state = ['context' => $context, 'started_at' => $now, 'off_at' => array_fill_keys(array_keys(self::PINS), $now)];
        }
        $state['evaluated_at'] = $now;
        $safe = ($input['safe'] ?? false) === true;
        $requested = array_fill_keys(array_keys(self::PINS), null);
        $temperature = $this->sample($input['temperature'] ?? null, $now, $state['started_at'], -40, 80);
        $gas = $this->sample($input['gas'] ?? null, $now, $state['started_at'], 0, 4095);
        $lux = $this->sample($input['lux'] ?? null, $now, $state['started_at'], 0, 65535);
        foreach (['heater', 'cooling_fan'] as $name) {
            $previous = $state['confirmed'][$name] ?? false;
            $v = $temperature['value'] ?? null;
            $desired = $v === null ? null : ($name === 'heater'
                ? ($v <= 27 ? true : ($v >= 28.5 ? false : $previous))
                : ($v >= 30 ? true : ($v <= 29 ? false : $previous)));
            $requested[$name] = $this->confirm($state, $name, $safe ? $desired : null, $temperature);
        }
        $baseline = $config['gas_calibration'] ?? null;
        $ratio = null;
        $raw = null;
        if ($safe && $gas && $gas['value'] > 0 && is_array($baseline) && ($baseline['confirmed'] ?? false) === true
            && ($baseline['response_direction'] ?? null) === 'increasing'
            && ($baseline['unit'] ?? null) === 'adc' && ($baseline['sensor_identifier'] ?? null) === 'gas_adc'
            && is_numeric($baseline['baseline_adc'] ?? null) && is_finite((float) $baseline['baseline_adc'])
            && $baseline['baseline_adc'] > 0 && $baseline['baseline_adc'] <= 4095) {
            $ratio = $gas['value'] / $baseline['baseline_adc'];
            // Compare scaled values to avoid floating-point boundary drift at 1.10/1.20.
            $raw = $gas['value'] * 100 < $baseline['baseline_adc'] * 110 ? 'LOW'
                : ($gas['value'] * 100 < $baseline['baseline_adc'] * 120 ? 'MEDIUM' : 'HIGH');
        }
        $classification = $this->confirm($state, 'gas_class', $raw, $gas) ?? 'UNKNOWN';
        if ($classification !== 'UNKNOWN') {
            $requested['exhaust_fan'] = match ($classification) {
                'HIGH' => true, 'LOW' => false, default => $state['exhaust_demand'] ?? null,
            };
            $state['exhaust_demand'] = $requested['exhaust_fan'];
        }
        $manual = $input['manual_light'] ?? null;
        if ($safe && is_bool($manual)) {
            $requested['light'] = $manual; // Already authorized, scoped, non-expired server command.
            unset($state['candidates']['light']);
        } else {
            $previous = $state['confirmed']['light'] ?? null;
            $v = $lux['value'] ?? null;
            $desired = $safe && ($input['lighting_mode'] ?? null) === 'auto' && $v !== null
                ? ($v < $config['min_lux'] ? true : ($v > $config['max_lux'] ? false : $previous)) : null;
            $requested['light'] = $this->confirm($state, 'light', $desired, $lux);
        }
        if ($requested['heater'] === true && $requested['cooling_fan'] === true) {
            $requested['heater'] = $requested['cooling_fan'] = null;
        }
        // A fault stops simulated scheduling immediately; confirmation is only for sensor transitions.
        $winner = null;
        foreach (self::PINS as $name => $pin) {
            if ($requested[$name] === true) {
                $winner = $name;
                break;
            }
        }
        $old = $state['selected'] ?? null;
        if ($old !== null && $old !== $winner) {
            $state['off_at'][$old] = $now;
        }
        $selected = $winner !== null && ($old === $winner || $now - $state['off_at'][$winner] >= 60) ? $winner : null;
        $state['selected'] = $selected;
        $actuators = [];
        foreach (self::PINS as $name => $pin) {
            $deferred = $requested[$name] === true && $selected !== $name;
            $actuators[$name] = ['gpio_target' => $pin, 'requested' => $requested[$name], 'deferred' => $deferred,
                'deferred_reason' => ! $deferred ? null : ($winner === $name ? 'minimum_off_60_seconds' : 'restricted_power_priority'),
                'scheduled_preview' => $selected === $name, 'applied' => null, 'physical_verified' => false,
                'status' => $requested[$name] === null ? 'unknown' : ($deferred ? 'deferred' : 'requested')];
        }
        $result = ['policy' => 'bench_adc_v1', 'schema_version' => 1, 'mode' => 'restricted_bench_preview',
            'physical_outputs_enabled' => false, 'firmware_supported' => false, 'maximum_active_loads' => 1,
            'safety_ready' => $safe, 'blocked_reason' => $input['blocked_reason'] ?? null,
            'gas' => ['classification' => $classification, 'candidate' => $raw, 'ratio' => $ratio,
                'unit' => 'adc', 'measurement_origin' => 'sensor', 'calibrated_nh3' => false],
            'actuators' => $actuators];

        return ['state' => $state, 'result' => $result];
    }

    private function sample(?array $sample, int $now, int $started, float $min, float $max): ?array
    {
        if (! $sample || ($sample['valid'] ?? false) !== true || ! is_int($sample['at'] ?? null)
            || ! is_string($sample['id'] ?? null) || $sample['id'] === ''
            || (! is_int($sample['value'] ?? null) && ! is_float($sample['value'] ?? null))
            || ! is_finite((float) $sample['value']) || $sample['value'] < $min || $sample['value'] > $max
            || $sample['at'] > $now || $sample['at'] < $started || $now - $sample['at'] > 30) {
            return null;
        }

        return $sample;
    }

    private function confirm(array &$state, string $key, bool|string|null $value, ?array $sample): bool|string|null
    {
        if ($value === null || $sample === null) {
            unset($state['candidates'][$key]);
            $state['unqualified'][$key] = true;

            return null;
        }
        $last = $state['candidates'][$key] ?? null;
        if ($last && ($sample['at'] < $last['at'] || ($sample['at'] !== $last['at'] && in_array($sample['id'], $last['ids'], true)))) {
            unset($state['candidates'][$key]);
            $state['unqualified'][$key] = true;

            return null;
        }
        if ($last && $sample['at'] - $last['at'] > 30) {
            $state['unqualified'][$key] = true;
        }
        if (! $last || $sample['at'] - $last['at'] > 30 || $last['value'] !== $value) {
            $last = ['value' => $value, 'since' => $sample['at'], 'at' => $sample['at'], 'id' => $sample['id'], 'ids' => [$sample['id']], 'count' => 1];
        } elseif ($sample['at'] > $last['at'] && $sample['id'] !== $last['id']) {
            $last['count']++;
            $last['at'] = $sample['at'];
            $last['id'] = $sample['id'];
            $last['ids'] = array_slice([...$last['ids'], $sample['id']], -3);
        }
        $state['candidates'][$key] = $last;
        if ($last['count'] >= 3 && $last['at'] - $last['since'] >= 30) {
            $state['confirmed'][$key] = $value;
            unset($state['unqualified'][$key]);

            return $value;
        }

        // Retain a valid demand while a new threshold is being confirmed; gas is explicitly UNKNOWN.
        return $key === 'gas_class' || ($state['unqualified'][$key] ?? false) ? null : ($state['confirmed'][$key] ?? null);
    }
}
