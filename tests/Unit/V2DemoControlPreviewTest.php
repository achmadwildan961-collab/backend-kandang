<?php

namespace Tests\Unit;

use App\Services\Firmware\V2\DemoControlPreview;
use PHPUnit\Framework\TestCase;
use Tests\Support\V2Fixtures;

class V2DemoControlPreviewTest extends TestCase
{
    use V2Fixtures;

    private function engine(): DemoControlPreview
    {
        return new DemoControlPreview(1, 'ESP32_DEVICE_A', 'ESP32_DEVICE_B');
    }

    public function test_exact_demo_boundaries_and_hysteresis_in_both_directions(): void
    {
        $memory = [];
        foreach ([[27.5, true, false], [27.75, true, false], [28, false, false], [28.25, false, false],
            [28.5, false, true], [28.25, false, true], [28, false, false], [27.75, false, false], [27.5, true, false]] as [$t, $heat, $cool]) {
            $result = $this->engine()->evaluate($this->config(), $this->input($t), $memory);
            $this->assertSame($heat, $result['demand']['heater']);
            $this->assertSame($cool, $result['demand']['cooling_fan']);
            $this->assertFalse($result['demand']['exhaust_fan']);
            $memory = $result['memory'];
        }
        $memory = [];
        foreach ([[10, true], [9, true], [8, false], [9, false], [15, true]] as [$ppm, $expected]) {
            $result = $this->engine()->evaluate($this->config(), $this->input(28, $ppm), $memory);
            $this->assertSame($expected, $result['demand']['exhaust_fan']);
            $this->assertFalse($result['demand']['cooling_fan']);
            $memory = $result['memory'];
        }
        $memory = [];
        foreach ([[49, true], [50, true], [100, true], [150, true], [151, false], [150, false], [50, false], [49, true]] as [$lux, $expected]) {
            $result = $this->engine()->evaluate($this->config(), $this->input(28, 0, $lux), $memory);
            $this->assertSame($expected, $result['demand']['light']);
            $memory = $result['memory'];
        }
    }

    public function test_four_demands_are_independent_and_never_report_physical_states(): void
    {
        foreach ([27, 28, 29] as $t) {
            foreach ([0, 10] as $gas) {
                foreach ([0, 200] as $lux) {
                    $result = $this->engine()->evaluate($this->config(), $this->input($t, $gas, $lux));
                    $this->assertSame(['heater' => $t < 28, 'light' => $lux < 50, 'cooling_fan' => $t > 28, 'exhaust_fan' => $gas >= 10], $result['demand']);
                    $this->assertFalse($result['automation_enabled']);
                    $this->assertFalse($result['physical_commands_enabled']);
                    $this->assertFalse($result['physical_verified']);
                    $this->assertNull($result['actuator_commands']);
                    $this->assertSame(array_fill_keys(array_keys($result['demand']), null), $result['reported_states']);
                }
            }
        }
    }

    public function test_interlock_across_full_range_and_even_conflicting_previous_states(): void
    {
        $config = $this->config();
        $memory = $this->engine()->evaluate($config, $this->input(27))['memory'];
        $memory['states']['heater'] = $memory['states']['cooling_fan'] = true;
        for ($t = -40; $t <= 80; $t += 0.25) {
            $states = $this->engine()->evaluate($config, $this->input($t), $memory)['demand'];
            $this->assertFalse($states['heater'] === true && $states['cooling_fan'] === true);
        }
        $bad = $this->engine()->evaluate($this->config(['heater_off' => 29]), $this->input(27));
        $this->assertSame([null, null, null, null], array_values($bad['demand']));
    }

    public function test_temperature_requires_exactly_five_valid_coherent_indoor_readings(): void
    {
        $cases = [];
        foreach ([null, NAN, INF, -INF, '27', true, -41, 81] as $value) {
            $input = $this->input(27, 10);
            $input['temperatures'][2]['value'] = $value;
            $cases[] = $input;
        }
        foreach (['sensor_identifier' => 'indoor_dht22_1', 'batch_key' => 'another-message', 'device_identifier' => 'ESP32_DEVICE_B',
            'coop_id' => 2, 'recorded_at' => $this->input()['now'] - 1, 'unit' => 'fahrenheit'] as $key => $value) {
            $input = $this->input(27, 10);
            $input['temperatures'][2][$key] = $value;
            $cases[] = $input;
        }
        $input = $this->input(27, 10);
        array_pop($input['temperatures']);
        $cases[] = $input;
        $input['temperatures'] = [...$input['temperatures'], ...$input['temperatures']];
        $cases[] = $input;
        foreach ($cases as $input) {
            $input['temp_avg'] = 27; // Untrusted precomputed average cannot repair a batch.
            $result = $this->engine()->evaluate($this->config(), $input);
            $this->assertNull($result['demand']['heater']);
            $this->assertNull($result['demand']['cooling_fan']);
            $this->assertTrue($result['demand']['exhaust_fan']);
            $this->assertContains('invalid_temperature_batch', $result['faults']);
        }
        $input = $this->input();
        foreach ([26, 27, 27.5, 28, 29] as $i => $value) {
            $input['temperatures'][$i]['value'] = $value; // Average is exactly 27.5.
        }
        $this->assertTrue($this->engine()->evaluate($this->config(), $input)['demand']['heater']);
    }

    public function test_freshness_future_invalid_gas_and_lux_do_not_reuse_on_state(): void
    {
        $memory = $this->engine()->evaluate($this->config(), $this->input(27, 10, 0))['memory'];
        foreach ([-1, 30, 31] as $offset) {
            $input = $this->input(27, 10, 0);
            $input['now'] += $offset;
            $result = $this->engine()->evaluate($this->config(), $input, $memory);
            $this->assertSame([null, null, null, null], array_values($result['demand']));
        }
        $input = $this->input(27, 10, 0);
        $input['now'] += 29;
        $this->assertTrue($this->engine()->evaluate($this->config(), $input)['demand']['heater']);
        foreach ([['unit' => 'adc'], ['source' => 'MQ135'], ['value' => NAN], ['value' => INF], ['value' => -1], ['value' => '10']] as $change) {
            $input = $this->input(27, 10, 0);
            $input['simulated_nh3'] = array_replace($input['simulated_nh3'], $change);
            $result = $this->engine()->evaluate($this->config(), $input, $memory);
            $this->assertNull($result['demand']['exhaust_fan']);
            $this->assertTrue($result['demand']['heater']);
        }
        foreach ([['unit' => 'adc'], ['source' => 'LDR'], ['value' => NAN], ['value' => -1], ['value' => 65536],
            ['device_identifier' => 'ESP32_DEVICE_A'], ['measurement_version' => null]] as $change) {
            $input = $this->input(27, 10, 0);
            $input['light'] = array_replace($input['light'], $change);
            $this->assertNull($this->engine()->evaluate($this->config(), $input, $memory)['demand']['light']);
        }
    }

    public function test_reboot_offline_expired_config_and_unconfigured_hold_are_unknown(): void
    {
        $config = $this->config();
        $memory = $this->engine()->evaluate($config, $this->input(27, 10, 0))['memory'];
        $band = $this->input(27.75, 9, 100);
        $this->assertTrue($this->engine()->evaluate($config, $band, $memory)['demand']['heater']);
        $band['boot_id'] = '00000000-0000-4000-8000-000000000099';
        $states = $this->engine()->evaluate($config, $band, $memory)['demand'];
        $this->assertSame(['heater' => null, 'light' => null, 'cooling_fan' => false, 'exhaust_fan' => null], $states);
        $band['online'] = false;
        $fault = $this->engine()->evaluate($config, $band, $memory);
        $this->assertSame([null, null, null, null], array_values($fault['demand']));
        $this->assertSame($config, $fault['memory']['configuration']);
        $expired = $this->config([], ['expires_at' => '2026-12-01T08:00:01Z']);
        $input = $this->input(27, 10, 0);
        $input['now']++;
        $this->assertSame([null, null, null, null], array_values($this->engine()->evaluate($expired, $input)['demand']));
        $this->assertSame([null, null, null, null], array_values($this->engine()->evaluate([], $input)['demand']));
    }

    public function test_manual_priority_authentication_ttl_scope_version_and_mode_transitions(): void
    {
        $config = $this->config(['lighting_mode' => 'manual']);
        $command = $this->fixture('light-command');
        $input = $this->input(28, 0, 200);
        $result = $this->engine()->evaluate($config, $input, [], $command, true);
        $this->assertTrue($result['demand']['light']); // Manual ON wins over bright lux.
        $command['desired_state'] = false;
        $this->assertFalse($this->engine()->evaluate($config, $this->input(28, 0, 0), [], $command, true)['demand']['light']);
        $this->assertNull($this->engine()->evaluate($config, $input, [], $command, false)['demand']['light']);
        foreach ([['config_version' => 2], ['coop_id' => 2], ['device_identifier' => 'ESP32_DEVICE_B'], ['boot_id' => '00000000-0000-4000-8000-000000000099'],
            ['retained' => true], ['expires_at' => '2026-12-01T08:00:00Z'], ['generated_at' => '2026-12-01T08:00:01Z'], ['desired_state' => 1]] as $change) {
            $this->assertNull($this->engine()->evaluate($config, $input, [], array_replace($command, $change), true)['demand']['light']);
        }
        $input['now'] += 30;
        $this->assertNull($this->engine()->evaluate($config, $input, $result['memory'], $command, true)['demand']['light']);
        $this->assertNull($this->engine()->evaluate($config, $this->input(), $result['memory'])['demand']['light']);
        $auto = $this->config([], ['config_version' => 2, 'message_id' => '00000000-0000-4000-8000-000000000022']);
        $this->assertNull($this->engine()->evaluate($auto, $this->input(28, 0, 100), $result['memory'], $command, true)['demand']['light']);
        $this->assertFalse($this->engine()->evaluate($auto, $this->input(), $result['memory'], $command, true)['demand']['light']);
    }

    public function test_out_of_order_samples_and_faults_preserve_version_watermarks(): void
    {
        $config = $this->config([], ['config_version' => 2]);
        $memory = $this->engine()->evaluate($config, $this->input(27, 10, 0))['memory'];
        $old = $this->input(27, 10, 0);
        foreach ($old['temperatures'] as &$reading) {
            $reading['recorded_at']--;
        }
        unset($reading);
        $old['simulated_nh3']['recorded_at']--;
        $old['light']['recorded_at']--;
        $result = $this->engine()->evaluate($config, $old, $memory);
        $this->assertSame([null, null, null, null], array_values($result['demand']));
        $this->assertSame($memory['sample_times'], $result['memory']['sample_times']);
        $offline = array_replace($old, ['online' => false]);
        $fault = $this->engine()->evaluate($config, $offline, $memory);
        $replay = $this->engine()->evaluate($this->config(), $this->input(27, 10, 0), $fault['memory']);
        $this->assertContains('Configuration replay.', $replay['faults']);
        $this->assertSame([null, null, null, null], array_values($replay['demand']));
        $malformed = $this->input();
        $malformed['temperatures'] = $malformed['light'] = $malformed['simulated_nh3'] = 'invalid';
        $this->assertSame([null, null, null, null], array_values($this->engine()->evaluate($config, $malformed)['demand']));
    }
}
