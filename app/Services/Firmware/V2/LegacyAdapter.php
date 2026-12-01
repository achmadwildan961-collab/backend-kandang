<?php

namespace App\Services\Firmware\V2;

use InvalidArgumentException;

/** Lossless read-only compatibility view; never converts legacy thresholds into a V2 config. */
class LegacyAdapter
{
    public function settings(array $operational, array $lighting): array
    {
        return ['legacy' => ['operational' => $operational, 'lighting' => $lighting],
            'v2_configuration' => null, 'status' => 'requires_explicit_v2_configuration',
            'reason' => 'No inferred hysteresis, ADC-to-ppm or ADC-to-lux conversion.'];
    }

    /** Mapping must come from human-verified hardware roles, never fan numbering. */
    public function states(array $legacy, array $verifiedFanRoles = []): array
    {
        if ($verifiedFanRoles !== []) {
            $keys = array_keys($verifiedFanRoles);
            $roles = array_values($verifiedFanRoles);
            sort($keys);
            sort($roles);
            if ($keys !== ['ventilation_fan_1', 'ventilation_fan_2'] || $roles !== ['cooling_fan', 'exhaust_fan']) {
                throw new InvalidArgumentException('Both distinct verified fan roles are required.');
            }
        }
        $states = ['heater' => $this->state($legacy['heating_lamp'] ?? null),
            'light' => $this->state($legacy['lighting_lamp'] ?? null), 'cooling_fan' => null, 'exhaust_fan' => null];
        foreach ($verifiedFanRoles as $old => $role) {
            $states[$role] = $this->state($legacy[$old] ?? null);
        }

        return ['legacy' => $legacy, 'states' => $states, 'physical_verified' => false,
            'fan_mapping' => $verifiedFanRoles === [] ? 'unresolved' : 'explicit'];
    }

    private function state(mixed $value): ?bool
    {
        return is_bool($value) ? $value : null;
    }
}
