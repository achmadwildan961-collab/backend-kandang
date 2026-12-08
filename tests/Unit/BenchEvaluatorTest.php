<?php

namespace Tests\Unit;

use App\Services\Calibration\BenchEvaluator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BenchEvaluatorTest extends TestCase
{
    private array $state = [];

    private array $config = ['min_lux' => 50, 'max_lux' => 150, 'gas_calibration' => [
        'baseline_adc' => 1000, 'confirmed' => true, 'response_direction' => 'increasing', 'unit' => 'adc', 'sensor_identifier' => 'gas_adc']];

    private function step(int $time, float $temp = 28, float $gas = 1000, float $lux = 200, array $override = []): array
    {
        $sample = fn ($v) => ['value' => $v, 'at' => $time, 'id' => 'sample-'.$time, 'valid' => true];
        $input = array_replace(['safe' => true, 'context' => 'boot1', 'temperature' => $sample($temp),
            'gas' => $sample($gas), 'lux' => $sample($lux), 'lighting_mode' => 'auto'], $override);
        $e = (new BenchEvaluator)->evaluate($this->config, $input, $this->state, $time);
        $this->state = $e['state'];
        $a = $e['result']['actuators'];
        $this->assertLessThanOrEqual(1, count(array_filter($a, fn ($a) => $a['scheduled_preview'])));
        $this->assertFalse($a['heater']['scheduled_preview'] && $a['cooling_fan']['scheduled_preview']);
        foreach ($a as $actuator) {
            $this->assertNull($actuator['applied']);
        }

        return $e['result'];
    }

    public static function thermalBoundaries(): array
    {
        return [[27, true, false], [27.01, false, false], [28.5, false, false], [29, false, false], [29.99, false, false], [30, false, true]];
    }

    #[DataProvider('thermalBoundaries')]
    public function test_thermal_boundaries(float $value, bool $heater, bool $cooling): void
    {
        $this->step(0, $value);
        $this->step(15, $value);
        $r = $this->step(30, $value);
        $this->assertSame($heater, $r['actuators']['heater']['requested']);
        $this->assertSame($cooling, $r['actuators']['cooling_fan']['requested']);
    }

    public function test_hysteresis_off_confirmation_and_reactivation_cooldown(): void
    {
        foreach ([0, 15, 30, 45, 60] as $t) {
            $r = $this->step($t, 27);
        }
        $this->assertTrue($r['actuators']['heater']['scheduled_preview']);
        $this->assertTrue($this->step(75, 28.49)['actuators']['heater']['requested']);
        $this->assertTrue($this->step(90, 28.5)['actuators']['heater']['requested']);
        $this->step(105, 28.5);
        $this->assertFalse($this->step(120, 28.5)['actuators']['heater']['requested']);
        foreach ([135, 150, 165, 179] as $t) {
            $r = $this->step($t, 27);
        }
        $this->assertTrue($r['actuators']['heater']['deferred']);
        $this->assertTrue($this->step(180, 27)['actuators']['heater']['scheduled_preview']);
        foreach ([195, 210, 225, 240, 255, 270] as $t) {
            $r = $this->step($t, 30);
        }
        $this->assertFalse($r['actuators']['heater']['requested']);
        $this->assertTrue($r['actuators']['cooling_fan']['scheduled_preview']);
        $this->assertTrue($this->step(285, 29.01)['actuators']['cooling_fan']['requested']);
        foreach ([300, 315, 330] as $t) {
            $r = $this->step($t, 29);
        }
        $this->assertFalse($r['actuators']['cooling_fan']['requested']);
    }

    public function test_distinct_samples_and_elapsed_time_are_both_required(): void
    {
        $this->step(0, 27);
        $same = ['value' => 27.0, 'at' => 0, 'id' => 'sample-0', 'valid' => true];
        $this->step(15, 27, override: ['temperature' => $same]);
        $this->assertNull($this->step(30, 27, override: ['temperature' => $same])['actuators']['heater']['requested']);
        $this->step(31, 27); // Gap > 30 resets continuity.
        $this->step(32, 27);
        $this->assertNull($this->step(33, 27)['actuators']['heater']['requested']);
        $this->assertTrue($this->step(61, 27)['actuators']['heater']['requested']);
    }

    public static function gasLevels(): array
    {
        return [[0, 'UNKNOWN'], [1099, 'LOW'], [1100, 'MEDIUM'], [1199, 'MEDIUM'], [1200, 'HIGH'], [4095, 'HIGH']];
    }

    public function test_replayed_batch_ids_and_unobserved_gap_require_new_confirmation(): void
    {
        $this->step(0, 27);
        $this->step(15, 27);
        $r = $this->step(30, 27, override: ['temperature' => ['value' => 27.0, 'valid' => true, 'at' => 30, 'id' => 'sample-0']]);
        $this->assertNull($r['actuators']['heater']['requested']);
        foreach ([45, 60, 75, 90] as $t) {
            $r = $this->step($t, 27);
        }
        $this->assertTrue($r['actuators']['heater']['scheduled_preview']);
        $r = $this->step(150, 27); // No poll during the outage: a new sample alone must not resume the relay.
        $this->assertNull($r['actuators']['heater']['requested']);
        $this->assertFalse($r['actuators']['heater']['scheduled_preview']);
        $this->step(165, 27);
        $r = $this->step(180, 27);
        $this->assertTrue($r['actuators']['heater']['requested']);
        $this->assertTrue($r['actuators']['heater']['deferred']);
    }

    #[DataProvider('gasLevels')]
    public function test_adc_classification_requires_confirmation(float $adc, string $class): void
    {
        $this->assertSame('UNKNOWN', $this->step(0, gas: $adc)['gas']['classification']);
        $this->assertSame('UNKNOWN', $this->step(15, gas: $adc)['gas']['classification']);
        $this->assertSame($class, $this->step(30, gas: $adc)['gas']['classification']);
    }

    public function test_missing_baseline_direction_and_invalid_samples_block_gas(): void
    {
        foreach ([null, ['baseline_adc' => 0], ['baseline_adc' => 4096], ['baseline_adc' => 1000, 'response_direction' => 'unknown'],
            ['baseline_adc' => 1000, 'response_direction' => 'decreasing'], ['baseline_adc' => 1000, 'unit' => 'ppm']] as $bad) {
            $this->state = [];
            $this->config['gas_calibration'] = $bad;
            foreach ([0, 15, 30] as $t) {
                $r = $this->step($t, gas: 4095);
            }
            $this->assertSame('UNKNOWN', $r['gas']['classification']);
            $this->assertNull($r['actuators']['exhaust_fan']['requested']);
        }
    }

    public function test_invalid_stale_future_and_fault_input_do_not_recover_or_reactivate(): void
    {
        foreach ([0, 15, 30, 45, 60] as $t) {
            $this->step($t, 27, 1300);
        }
        foreach ([null, ['value' => NAN, 'at' => 75, 'id' => 'x', 'valid' => true],
            ['value' => 900.0, 'at' => 76, 'id' => 'x', 'valid' => true],
            ['value' => 900.0, 'at' => 44, 'id' => 'x', 'valid' => true],
            ['value' => 4096.0, 'at' => 75, 'id' => 'x', 'valid' => true]] as $bad) {
            $r = $this->step(75, override: ['gas' => $bad, 'temperature' => null]);
            $this->assertSame('UNKNOWN', $r['gas']['classification']);
            $this->assertNull($r['actuators']['heater']['requested']);
        }
        $r = $this->step(90, 27, 1300);
        $this->assertNull($r['actuators']['heater']['requested']);
        $this->assertSame('UNKNOWN', $r['gas']['classification']);
        $r = $this->step(105, 27, 1300, override: ['safe' => false]);
        foreach ($r['actuators'] as $a) {
            $this->assertNull($a['requested']);
        }
        $this->assertNull($this->step(120, 27, override: ['context' => 'newboot'])['actuators']['heater']['requested']);
    }

    public function test_priority_retains_deferred_demands_exhaust_high_medium_low(): void
    {
        foreach ([0, 15, 30, 45, 60] as $t) {
            $r = $this->step($t, 27, 1300, 20);
        }
        $this->assertTrue($r['actuators']['exhaust_fan']['scheduled_preview']);
        $this->assertTrue($r['actuators']['heater']['requested']);
        $this->assertTrue($r['actuators']['heater']['deferred']);
        $this->assertTrue($r['actuators']['light']['deferred']);
        foreach ([75, 90, 105] as $t) {
            $r = $this->step($t, 27, 1150, 20);
        }
        $this->assertSame('MEDIUM', $r['gas']['classification']);
        $this->assertTrue($r['actuators']['exhaust_fan']['requested']);
        foreach ([120, 135, 150] as $t) {
            $r = $this->step($t, 27, 1000, 20);
        }
        $this->assertFalse($r['actuators']['exhaust_fan']['requested']);
        $this->assertTrue($r['actuators']['heater']['deferred']);
        $this->assertTrue($this->step(165, 27, 1000, 20)['actuators']['heater']['scheduled_preview']);
    }

    public function test_light_strict_boundaries_hysteresis_manual_and_invalid(): void
    {
        foreach ([0, 15, 30, 45, 60] as $t) {
            $r = $this->step($t, lux: 49.99);
        }
        $this->assertTrue($r['actuators']['light']['scheduled_preview']);
        foreach ([75 => 50, 90 => 150] as $t => $lux) {
            $this->assertTrue($this->step($t, lux: $lux)['actuators']['light']['requested']);
        }
        foreach ([105, 120, 135] as $t) {
            $r = $this->step($t, lux: 150.01);
        }
        $this->assertFalse($r['actuators']['light']['requested']);
        $this->assertFalse($this->step(150, lux: 0, override: ['manual_light' => false, 'lighting_mode' => 'manual'])['actuators']['light']['requested']);
        $r = $this->step(165, lux: 500, override: ['manual_light' => true, 'lighting_mode' => 'manual']);
        $this->assertTrue($r['actuators']['light']['requested']);
        $this->assertTrue($r['actuators']['light']['deferred']);
        $this->assertNull($this->step(180, lux: 0, override: ['lighting_mode' => 'manual'])['actuators']['light']['requested']);
        $this->assertNull($this->step(195, override: ['lux' => null])['actuators']['light']['requested']);
    }
}
