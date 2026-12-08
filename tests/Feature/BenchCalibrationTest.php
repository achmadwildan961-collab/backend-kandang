<?php

namespace Tests\Feature;

use App\Services\Calibration\BenchConfiguration;
use App\Services\Calibration\BenchControl;
use App\Services\Integration\V2\Dispatcher;
use App\Services\Integration\V2\Lighting;
use App\Services\SensorCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\V2TestCase;

class BenchCalibrationTest extends V2TestCase
{
    public function test_zero_after_high_preserves_incident_and_legacy_policy_is_explicitly_inactive(): void
    {
        $this->ready();
        foreach ([0, 15, 15] as $seconds) {
            $this->travel($seconds)->seconds();
            $this->sample();
        }
        $events = $this->coop->events()->where('event_type', 'phase8_4_v2_abnormal')->count();
        $this->getJson("/api/v1/coops/{$this->coop->id}/sensors/latest?schema_version=2")->assertOk()
            ->assertJsonPath('data.gas.alert_policy', 'bench_adc_v1')->assertJsonPath('data.gas.legacy_alert_enabled', false)
            ->assertJsonPath('data.gas.condition', 'unknown')->assertJsonPath('data.bench_control.gas.classification', 'HIGH');
        foreach ([15, 15, 15] as $seconds) {
            $this->travel($seconds)->seconds();
            $this->assertSame('UNKNOWN', $this->sample(0)['gas']['classification']);
        }
        $this->assertSame($events, $this->coop->events()->where('event_type', 'phase8_4_v2_abnormal')->count());
        $this->assertSame(0, $this->coop->events()->where('event_type', 'phase8_4_v2_recovery')->count());
        $this->assertSame(0, $this->coop->events()->where('event_type', 'high_gas_level')->count());
    }

    private function path(): string
    {
        return "/api/v1/coops/{$this->coop->id}/calibration/bench";
    }

    private function payload(array $overrides = []): array
    {
        return array_replace(['policy' => 'bench_adc_v1', 'enabled' => true, 'device_id' => $this->device->id,
            'expected_revision' => 0, 'ttl_seconds' => 3600, 'min_lux' => 50, 'max_lux' => 150,
            'gas_calibration' => ['baseline_adc' => 1000, 'unit' => 'adc', 'sensor_identifier' => 'gas_adc',
                'response_direction' => 'increasing', 'confirmed' => true, 'measured_at' => now()->toISOString(),
                'sample_count' => 10, 'reference' => 'Operator measured bench baseline; no animals']], $overrides);
    }

    private function ready(array $settings = []): void
    {
        $this->applied($settings);
        DB::table('v2_sessions')->where('device_id', $this->device->id)->update(['protocol' => 'v2.1',
            'enrolled_until' => now()->addHour(), 'last_feedback_at' => now()]);
        $this->asUser($this->admin)->putJson($this->path(), $this->payload())->assertOk();
        $this->coop->settings()->update(['gas_threshold' => 100]);
    }

    private function sample(float $gas = 1300, float $temperature = 27): array
    {
        DB::table('v2_sessions')->where('device_id', $this->device->id)->update(['last_feedback_at' => now()]);
        $this->batch(values: array_fill_keys(SensorCatalog::indoorIdentifiers(), $temperature) + ['gas_adc' => $gas]);

        return app(BenchControl::class)->evaluate($this->coop);
    }

    public function test_admin_scoped_revision_validation_and_no_baseline_backfill(): void
    {
        $this->assertDatabaseCount('bench_calibration_revisions', 0);
        $this->getJson($this->path())->assertUnauthorized();
        $this->asUser($this->user)->getJson($this->path())->assertOk()->assertJsonPath('data.calibration', null);
        $this->asUser($this->outsider)->getJson($this->path())->assertForbidden();
        $this->asUser($this->user)->putJson($this->path(), $this->payload())->assertForbidden();
        $this->asUser($this->admin)->putJson($this->path(), $this->payload(['device_id' => $this->outdoor->id]))->assertNotFound();
        foreach (['baseline_adc' => 0, 'unit' => 'ppm', 'confirmed' => false, 'measured_at' => now()->addMinute()->toISOString(), 'sample_count' => 2] as $key => $bad) {
            $p = $this->payload();
            $p['gas_calibration'][$key] = $bad;
            $this->putJson($this->path(), $p)->assertUnprocessable();
        }
        $this->putJson($this->path(), $this->payload(['min_lux' => 150]))->assertUnprocessable();
        $this->putJson($this->path(), $this->payload(['physical_outputs_enabled' => true]))->assertUnprocessable();
        $this->putJson($this->path(), $this->payload(['gas_calibration' => null]))->assertOk()
            ->assertJsonPath('data.calibration.revision', 1)->assertJsonPath('data.preview.gas.classification', 'UNKNOWN');
        $this->putJson($this->path(), $this->payload())->assertConflict();
        $this->putJson($this->path(), $this->payload(['expected_revision' => 1]))->assertOk()->assertJsonPath('data.calibration.revision', 2);
        $this->assertDatabaseCount('bench_calibration_revisions', 2);
        $this->assertSame($this->admin->id, app(BenchConfiguration::class)->current($this->coop)['confirmed_by']);
        $this->assertDatabaseCount('v2_deliveries', 0);
    }

    public function test_ingestion_monitoring_events_deduplicate_and_recover_compatible_with_smart_alarm(): void
    {
        $this->ready();
        $this->sample();
        $this->travel(15)->seconds();
        $this->sample();
        $this->travel(15)->seconds();
        $r = $this->sample();
        $this->assertSame('HIGH', $r['gas']['classification']);
        $events = fn () => $this->coop->events()->get()->filter(fn ($e) => ($e->metadata['policy'] ?? '') === 'bench_adc_v1' && $e->event_type !== 'configuration_changed')->values();
        $this->assertCount(1, $events());
        $id = $events()[0]->id;
        $this->assertSame('critical', $events()[0]->severity);
        $this->assertSame('adc', $events()[0]->metadata['unit']);
        $this->assertSame('phase8_4_v2_abnormal', $events()[0]->event_type);
        $this->assertDatabaseHas('notifications', ['system_event_id' => $id, 'user_id' => $this->user->id]);
        for ($i = 0; $i < 5; $i++) {
            app(BenchControl::class)->evaluate($this->coop);
        }
        $this->assertCount(1, $events());
        $this->assertSame($id, $events()[0]->id);
        $this->assertSame(0, $this->coop->events()->where('event_type', 'high_gas_level')->count());
        $this->asUser($this->user)->getJson("/api/v1/coops/{$this->coop->id}/sensors/latest?schema_version=2")
            ->assertOk()->assertJsonPath('data.bench_control.gas.classification', 'HIGH')->assertJsonPath('data.bench_control.actuators.exhaust_fan.applied', null);
        foreach ([1, 2, 3] as $i) {
            $this->travel(15)->seconds();
            $r = $this->sample(1000);
        }
        $this->assertSame('LOW', $r['gas']['classification']);
        $this->assertCount(2, $events());
        $this->assertSame('phase8_4_v2_recovery', $events()[1]->event_type);
        $this->assertSame($events()[0]->metadata['signal'], $events()[1]->metadata['signal']);
        $this->assertFalse($r['actuators']['exhaust_fan']['requested']);
        $this->getJson($this->uri('monitoring'))->assertOk()->assertJsonPath('data.physical_commands_enabled', false);
    }

    public function test_source_mapping_partial_future_stale_and_baseline_direction_fail_closed(): void
    {
        $this->ready();
        $this->sample();
        $this->travel(15)->seconds();
        $this->sample();
        $this->travel(15)->seconds();
        $this->batch(values: ['indoor_dht22_1' => 27, 'gas_adc' => 1300]);
        $this->assertNull(app(BenchControl::class)->evaluate($this->coop)['actuators']['heater']['requested']);
        config(['mqtt.device_sensors.'.$this->device->device_identifier => []]);
        $this->assertSame('UNKNOWN', app(BenchControl::class)->evaluate($this->coop)['gas']['classification']);
        config(['mqtt.device_sensors.'.$this->device->device_identifier => [...SensorCatalog::indoorIdentifiers(), 'gas_adc']]);
        $gasId = DB::table('sensor_readings')->where('sensor_identifier', 'gas_adc')->max('id');
        DB::table('sensor_readings')->where('id', $gasId)->update(['recorded_at' => now()->addMinute()]);
        $this->assertSame('UNKNOWN', app(BenchControl::class)->evaluate($this->coop)['gas']['classification']);
        $this->travel(100)->seconds();
        $this->assertSame('UNKNOWN', app(BenchControl::class)->evaluate($this->coop)['gas']['classification']);
        $p = $this->payload(['expected_revision' => 1]);
        $p['gas_calibration']['response_direction'] = 'unknown';
        $this->asUser($this->admin)->putJson($this->path(), $p)->assertOk();
        foreach ([1, 2, 3] as $i) {
            $this->travel(15)->seconds();
            $r = $this->sample();
        }
        $this->assertSame('UNKNOWN', $r['gas']['classification']);
        $this->assertNull($r['actuators']['exhaust_fan']['requested']);
    }

    public function test_offline_expired_session_config_and_reboot_clear_scheduling_without_recovery(): void
    {
        $this->ready();
        foreach ([0, 15, 15, 15, 15] as $delta) {
            $this->travel($delta)->seconds();
            $r = $this->sample();
        }
        $this->assertTrue($r['actuators']['exhaust_fan']['scheduled_preview']);
        $this->device->update(['connection_status' => 'offline']);
        $this->assertFalse(app(BenchControl::class)->evaluate($this->coop)['safety_ready']);
        $this->device->update(['connection_status' => 'online']);
        DB::table('v2_sessions')->update(['enrolled_until' => now()]);
        $this->assertSame('UNKNOWN', app(BenchControl::class)->evaluate($this->coop)['gas']['classification']);
        DB::table('v2_sessions')->update(['enrolled_until' => now()->addHour(), 'boot_id' => (string) Str::uuid()]);
        $r = app(BenchControl::class)->evaluate($this->coop);
        $this->assertFalse($r['safety_ready']);
        foreach ($r['actuators'] as $a) {
            $this->assertFalse($a['scheduled_preview']);
        }
        $current = app(BenchConfiguration::class)->current($this->coop)['configuration'];
        $current['expires_at'] = now()->toISOString();
        DB::table('bench_calibration_revisions')->update(['configuration' => json_encode($current)]);
        $this->assertFalse(app(BenchControl::class)->evaluate($this->coop)['safety_ready']);
        foreach (['{}', 'null', 'true', '"invalid"'] as $invalid) {
            DB::table('bench_calibration_revisions')->update(['configuration' => $invalid]);
            $this->assertTrue(app(BenchConfiguration::class)->enabled($this->coop));
            $this->assertSame('UNKNOWN', app(BenchControl::class)->evaluate($this->coop)['gas']['classification']);
        }
    }

    public function test_existing_manual_intent_is_preserved_but_cannot_publish_unsupported_bench_policy(): void
    {
        $this->ready(['lighting_mode' => 'manual']);
        $this->travel(1)->seconds();
        $row = app(Lighting::class)->manual($this->device, $this->admin, (string) Str::uuid(), 1, true, 30);
        $this->assertSame('blocked', app(Dispatcher::class)->dispatch($row->id));
        $r = app(BenchControl::class)->evaluate($this->coop);
        $this->assertTrue($r['actuators']['light']['requested']);
        $this->assertTrue($r['actuators']['light']['deferred']);
        $this->assertNull($r['actuators']['light']['applied']);
        $this->assertNull(app(Lighting::class)->automatic($this->device));
        $this->admin->update(['status' => 'inactive']);
        $this->assertNull(app(BenchControl::class)->evaluate($this->coop)['actuators']['light']['requested']);
        $this->travel(31)->seconds();
        $this->assertNull(app(BenchControl::class)->evaluate($this->coop)['actuators']['light']['requested']);
    }

    public function test_additive_migration_rollback_preserves_legacy_data(): void
    {
        $migration = require database_path('migrations/2026_12_06_000001_create_bench_calibration_tables.php');
        $count = DB::table('devices')->count();
        $migration->down();
        $this->assertFalse(Schema::hasTable('bench_control_states'));
        $this->assertSame($count, DB::table('devices')->count());
        $migration->up();
        $this->assertDatabaseCount('bench_calibration_revisions', 0);
    }

    public function test_wrong_adc_source_unit_and_disabled_notification_preference(): void
    {
        $this->ready();
        $settings = $this->coop->settings()->first();
        $settings->update(['notification_preferences' => array_replace($settings->notification_preferences, ['gas_alerts' => false])]);
        foreach ([0, 15, 15] as $delta) {
            $this->travel($delta)->seconds();
            $this->sample();
        }
        $event = $this->coop->events()->where('event_type', 'phase8_4_v2_abnormal')->get()
            ->first(fn ($e) => ($e->metadata['policy'] ?? null) === 'bench_adc_v1');
        $this->assertNotNull($event);
        $this->assertDatabaseMissing('notifications', ['system_event_id' => $event->id]);
        $id = DB::table('sensor_readings')->where('sensor_identifier', 'gas_adc')->max('id');
        DB::table('sensor_readings')->where('id', $id)->update(['unit' => 'ppm']);
        $this->assertSame('UNKNOWN', app(BenchControl::class)->evaluate($this->coop)['gas']['classification']);
        DB::table('sensor_readings')->where('id', $id)->update(['unit' => 'adc', 'device_id' => $this->outdoor->id]);
        $this->assertSame('UNKNOWN', app(BenchControl::class)->evaluate($this->coop)['gas']['classification']);
        $this->assertSame(0, $this->coop->events()->where('event_type', 'phase8_4_v2_recovery')->count());
    }
}
