<?php

namespace Tests\Unit;

use App\Services\Firmware\ContractSchema;
use App\Services\Firmware\V2\Contract;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tests\Support\V2Fixtures;

class V2ContractTest extends TestCase
{
    use V2Fixtures;

    public function test_versioned_lock_fixtures_schemas_and_v1_artifacts_are_intact(): void
    {
        $root = __DIR__.'/../../contracts/firmware';
        foreach ([$root, $root.'/v2'] as $directory) {
            $lock = json_decode(file_get_contents($directory.'/contract-lock.json'), true, flags: JSON_THROW_ON_ERROR);
            $this->assertFalse($lock['hardware_approved']);
            $this->assertFalse($lock['physical_commands_enabled']);
            $this->assertFalse($lock['existing_wire_changed']);
            foreach ($lock['schemas'] as $file => $hash) {
                $this->assertSame($hash, hash_file('sha256', "$directory/schemas/$file"));
            }
            foreach ($lock['fixtures'] as $fixture) {
                $this->assertSame($fixture['sha256'], hash_file('sha256', $directory.'/'.$fixture['file']));
                $payload = json_decode(file_get_contents($directory.'/'.$fixture['file']), true, flags: JSON_THROW_ON_ERROR);
                $schema = json_decode(file_get_contents($directory.'/schemas/'.$fixture['schema'].'.json'), true, flags: JSON_THROW_ON_ERROR);
                (new ContractSchema)->check($schema, $payload);
                if ($directory !== $root) {
                    (new Contract)->validate($fixture['schema'], $payload);
                }
            }
        }
    }

    public function test_strict_schema_rejects_types_unknown_fields_units_and_nonfinite_values(): void
    {
        $bad = [];
        foreach ([['schema_version' => 1], ['schema_version' => '2'], ['extra' => true], ['config_version' => 0],
            ['config_version' => 2147483648], ['coop_id' => '1'], ['generated_at' => '2026-02-30T08:00:00Z'],
            ['expires_at' => '2026-12-01T10:00:00Z'], ['expires_at' => '2026-12-01T08:00:00Z'],
            ['payload_hash' => str_repeat('0', 64)]] as $change) {
            $bad[] = array_replace($this->config(), $change);
        }
        foreach ([['heater_on' => NAN], ['heater_off' => INF], ['gas_unit' => 'adc'], ['gas_source' => 'MQ135'],
            ['physical_outputs_enabled' => true], ['heater_on' => 28], ['heater_off' => 29], ['cooling_off' => 28.5],
            ['min_lux' => 150], ['min_lux' => -1], ['max_gas_simulated' => 8], ['critical_gas_simulated' => 10],
            ['freshness_seconds' => 0], ['min_temp' => 27], ['heater_on' => '27.5']] as $settings) {
            $payload = $this->config();
            $payload['settings'] = array_replace($payload['settings'], $settings);
            $bad[] = $payload;
        }
        foreach ($bad as $payload) {
            $this->reject(fn () => (new Contract)->validate('config', $payload));
        }
        foreach (['report', 'ack', 'display', 'light-command'] as $kind) {
            $this->reject(fn () => (new Contract)->validate($kind, $this->fixture($kind) + ['extra' => 1]));
        }
        $report = $this->fixture('report');
        $report['states']['light'] = 1;
        $this->reject(fn () => (new Contract)->validate('report', $report));
        $report = $this->fixture('report');
        $report['feedback_kind'] = 'physical';
        $this->reject(fn () => (new Contract)->validate('report', $report));
    }

    public function test_configuration_lifecycle_scope_replay_collision_expiry_and_saved_snapshot(): void
    {
        $contract = new Contract;
        $one = $this->config();
        $now = $this->input()['now'];
        $this->assertSame('accepted', $contract->configuration($one, $now, 1, 'ESP32_DEVICE_A'));
        $saved = json_decode(json_encode($one, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('duplicate', $contract->configuration($one, $now, 1, 'ESP32_DEVICE_A', $saved));
        $two = $this->config([], ['config_version' => 2, 'message_id' => '00000000-0000-4000-8000-000000000012']);
        $this->assertSame('accepted', $contract->configuration($two, $now, 1, 'ESP32_DEVICE_A', $saved));
        $this->reject(fn () => $contract->configuration($one, $now, 1, 'ESP32_DEVICE_A', $two));
        $collision = $this->config(['lighting_mode' => 'manual']);
        $this->reject(fn () => $contract->configuration($collision, $now, 1, 'ESP32_DEVICE_A', $saved));
        $reused = $this->config([], ['config_version' => 2]);
        $this->reject(fn () => $contract->configuration($reused, $now, 1, 'ESP32_DEVICE_A', $saved));
        $this->reject(fn () => $contract->configuration($one, $now, 2, 'ESP32_DEVICE_A'));
        $this->reject(fn () => $contract->configuration($one, $now, 1, 'ESP32_DEVICE_B'));
        $this->reject(fn () => $contract->configuration($one, $now - 1, 1, 'ESP32_DEVICE_A'));
        $this->reject(fn () => $contract->configuration($one, $now + 3600, 1, 'ESP32_DEVICE_A', $saved));
        $saved['settings']['heater_on'] = 26;
        $this->reject(fn () => $contract->configuration($two, $now, 1, 'ESP32_DEVICE_A', $saved));
    }

    public function test_v2_payloads_do_not_pass_as_legacy_integration_or_telemetry(): void
    {
        $root = __DIR__.'/../../contracts/firmware/schemas';
        foreach (['config' => 'config-operational', 'report' => 'report', 'ack' => 'ack', 'display' => 'display'] as $v2 => $v1) {
            $schema = json_decode(file_get_contents("$root/$v1.json"), true, flags: JSON_THROW_ON_ERROR);
            $this->reject(fn () => (new ContractSchema)->check($schema, $this->fixture($v2)));
        }
        $telemetry = json_decode(file_get_contents(__DIR__.'/../../contracts/firmware/fixtures/telemetry-indoor.json'), true, flags: JSON_THROW_ON_ERROR);
        $schema = json_decode(file_get_contents("$root/telemetry.json"), true, flags: JSON_THROW_ON_ERROR);
        $this->reject(fn () => (new ContractSchema)->check($schema, $telemetry + ['schema_version' => 2]));
    }

    public function test_display_never_calls_null_or_stale_values_fresh_and_commands_have_bounded_ttl(): void
    {
        foreach ([['value' => null], ['recorded_at' => null], ['recorded_at' => '2026-12-01T07:59:30Z'],
            ['recorded_at' => '2026-12-01T08:00:01Z'], ['status' => 'stale']] as $change) {
            $display = $this->fixture('display');
            $display['temperatures']['indoor'] = array_replace($display['temperatures']['indoor'], $change);
            $this->reject(fn () => (new Contract)->validate('display', $display));
        }
        $command = $this->fixture('light-command');
        $command['expires_at'] = '2026-12-01T08:00:31Z';
        $this->reject(fn () => (new Contract)->validate('light-command', $command));
    }

    private function reject(callable $action): void
    {
        try {
            $action();
            $this->fail('Invalid V2 proposal accepted.');
        } catch (InvalidArgumentException $e) {
            $this->assertNotEmpty($e->getMessage());
        }
    }
}
