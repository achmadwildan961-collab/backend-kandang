<?php

namespace Tests\Unit;

use App\Services\Firmware\V2\LegacyAdapter;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class V2LegacyAdapterTest extends TestCase
{
    public function test_legacy_thresholds_are_preserved_without_inventing_hysteresis_or_converting_units(): void
    {
        $operational = ['minimum_outdoor_temperature' => 20, 'minimum_indoor_temperature' => null,
            'maximum_indoor_temperature' => 30, 'gas_threshold' => 1500, 'gas_unit' => 'adc', 'config_version' => 7];
        foreach ([['lighting_mode' => 'automatic', 'dark_threshold' => 500, 'threshold_unit' => 'adc'],
            ['lighting_mode' => 'auto', 'min_lux' => null, 'max_lux' => null, 'config_version' => 3]] as $lighting) {
            $result = (new LegacyAdapter)->settings($operational, $lighting);
            $this->assertSame(['operational' => $operational, 'lighting' => $lighting], $result['legacy']);
            $this->assertNull($result['v2_configuration']);
            $this->assertSame('requires_explicit_v2_configuration', $result['status']);
        }
    }

    public function test_fan_roles_require_explicit_bijective_mapping_and_keep_unknown_states(): void
    {
        $legacy = ['heating_lamp' => true, 'lighting_lamp' => false, 'ventilation_fan_1' => true, 'ventilation_fan_2' => null];
        $adapter = new LegacyAdapter;
        $result = $adapter->states($legacy);
        $this->assertSame($legacy, $result['legacy']);
        $this->assertSame(['heater' => true, 'light' => false, 'cooling_fan' => null, 'exhaust_fan' => null], $result['states']);
        $mapped = $adapter->states($legacy, ['ventilation_fan_1' => 'exhaust_fan', 'ventilation_fan_2' => 'cooling_fan']);
        $this->assertTrue($mapped['states']['exhaust_fan']);
        $this->assertNull($mapped['states']['cooling_fan']);
        $this->assertFalse($mapped['physical_verified']);
        $this->assertNull($adapter->states(['heating_lamp' => 1])['states']['heater']);
        $this->expectException(InvalidArgumentException::class);
        $adapter->states($legacy, ['ventilation_fan_1' => 'cooling_fan', 'ventilation_fan_2' => 'cooling_fan']);
    }
}
