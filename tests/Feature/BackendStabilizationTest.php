<?php

namespace Tests\Feature;

use App\Services\AlertEvaluationService;
use App\Services\EventRecorder;
use App\Services\Mqtt\TelemetryIngestor;
use App\Services\SensorAggregationService;
use App\Services\SensorCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\ApiTestCase;

class BackendStabilizationTest extends ApiTestCase
{
    private function latest(): array
    {
        return app(SensorAggregationService::class)->latest($this->coop);
    }

    private function ingest(string $id, array $data, string $kind = 'telemetry', $at = null): string
    {
        return app(TelemetryIngestor::class)->ingest("smart-kandang/coops/{$this->coop->id}/devices/{$this->device->device_identifier}/$kind",
            json_encode(['message_id' => $id, 'sent_at' => ($at ?? now())->toISOString()] + $data));
    }

    public function test_admin_gas_500_to_1500_persists_across_gets_and_new_login_and_recalculates(): void
    {
        $this->coop->settings()->update(['gas_threshold' => 500]);
        $this->reading('gas_adc', 1041);
        app(AlertEvaluationService::class)->evaluate($this->coop);
        $this->assertSame('warning', $this->latest()['gas']['condition']);
        $url = "/api/v1/coops/{$this->coop->id}/settings";
        $this->asUser($this->admin)->putJson($url, $this->settings(['gas_threshold' => 1500, 'minimum_indoor_temperature' => 17, 'maximum_indoor_temperature' => 31]))
            ->assertOk()->assertJsonPath('data.gas_threshold', 1500)->assertJsonPath('data.config_version', 2)
            ->assertJsonPath('data.configuration_status.device_applied', false);
        for ($i = 0; $i < 2; $i++) {
            $this->getJson($url)->assertOk()->assertJsonPath('data.gas_threshold', 1500)
                ->assertJsonPath('data.minimum_indoor_temperature', 17)->assertJsonPath('data.maximum_indoor_temperature', 31);
        }
        $this->admin->tokens()->delete();
        $this->asUser($this->admin)->getJson($url)->assertOk()->assertJsonPath('data.gas_threshold', 1500);
        $this->assertDatabaseHas('coop_settings', ['coop_id' => $this->coop->id, 'gas_threshold' => 1500]);
        $this->assertSame('normal', $this->latest()['gas']['condition']);
        $this->travel(1)->seconds();
        $this->reading('gas_adc', 1501);
        app(AlertEvaluationService::class)->evaluate($this->coop);
        app(AlertEvaluationService::class)->evaluate($this->coop);
        $this->assertSame(2, $this->coop->events()->where('event_type', 'high_gas_level')->count());
        $this->assertSame(1, $this->coop->events()->where('event_type', 'sensor_recovered')->count());
    }

    public function test_invalid_and_unauthorized_settings_never_partially_write(): void
    {
        $url = "/api/v1/coops/{$this->coop->id}/settings";
        $before = $this->coop->settings()->first()->getAttributes();
        foreach ([$this->user, $this->outsider] as $user) {
            $this->asUser($user)->putJson($url, $this->settings(['gas_threshold' => 500]))->assertForbidden();
        }
        $this->asUser($this->admin);
        foreach ([0, -1, 4096, 1500.5, null, 'bad'] as $value) {
            $this->putJson($url, $this->settings(['gas_threshold' => $value, 'maximum_indoor_temperature' => 31]))->assertUnprocessable();
        }
        $this->putJson($url, $this->settings(['expected_config_version' => 99]))->assertConflict();
        $this->assertSame($before, $this->coop->settings()->first()->getAttributes());
        $this->assertDatabaseCount('system_events', 0);
    }

    public function test_zero_stale_invalid_missing_and_offline_gas_never_recover_an_incident(): void
    {
        $this->reading('gas_adc', 2000);
        app(AlertEvaluationService::class)->evaluate($this->coop);
        $event = $this->coop->events()->first();
        $this->assertSame(now()->toISOString(), $event->metadata['sample_at']);
        $this->travel(1)->seconds();
        $this->reading('gas_adc', 0);
        $this->assertSame('unknown', $this->latest()['gas']['condition']);
        $this->assertSame(0.0, $this->latest()['gas']['value']); // Diagnostic zero retained.
        app(AlertEvaluationService::class)->evaluate($this->coop);
        $this->travel(1)->seconds();
        $this->reading('gas_adc', 9000);
        $this->assertSame('unknown', $this->latest()['gas']['condition']);
        app(AlertEvaluationService::class)->evaluate($this->coop);
        $this->travel(301)->seconds();
        app(AlertEvaluationService::class)->evaluate($this->coop);
        $this->coop->readings()->delete();
        $this->assertSame('unknown', $this->latest()['gas']['condition']);
        $this->reading('gas_adc', 1000);
        $this->device->update(['connection_status' => 'offline']);
        $this->assertSame('unknown', $this->latest()['gas']['condition']);
        app(AlertEvaluationService::class)->evaluate($this->coop);
        $this->assertSame(0, $this->coop->events()->where('event_type', 'sensor_recovered')->count());
        $this->device->update(['connection_status' => 'online']);
        $this->travel(1)->seconds();
        $this->reading('gas_adc', 1000);
        app(AlertEvaluationService::class)->evaluate($this->coop);
        $this->assertSame(1, $this->coop->events()->where('event_type', 'sensor_recovered')->count());
    }

    public function test_heartbeat_disconnect_and_reconnect_do_not_create_gas_measurements_or_transitions(): void
    {
        $this->reading('gas_adc', 2000); // Existing sample not evaluated by a heartbeat.
        $this->ingest('offline', ['status' => 'offline'], 'status');
        $this->travel(1)->seconds();
        $this->ingest('online', ['status' => 'online'], 'status');
        $this->assertDatabaseCount('sensor_readings', 1);
        $this->assertSame(0, $this->coop->events()->where('event_type', 'high_gas_level')->count());
        $this->assertSame(1, $this->coop->events()->where('event_type', 'device_disconnected')->count());
        $this->assertSame(1, $this->coop->events()->where('event_type', 'device_reconnected')->count());
    }

    public function test_mqtt_duplicate_and_zero_after_high_do_not_replay_or_recover(): void
    {
        $high = ['readings' => [['sensor_identifier' => 'gas_adc', 'value' => 2000]]];
        $this->assertSame('accepted', $this->ingest('high', $high));
        $this->assertSame('duplicate', $this->ingest('high', $high));
        $this->travel(1)->seconds();
        $this->ingest('zero', ['readings' => [['sensor_identifier' => 'gas_adc', 'value' => 0]]]);
        $this->travel(1)->seconds();
        $this->ingest('offline', ['status' => 'offline'], 'status');
        $this->assertSame(1, $this->coop->events()->where('event_type', 'high_gas_level')->count());
        $this->assertSame(0, $this->coop->events()->where('event_type', 'sensor_recovered')->count());
        $this->assertTrue($this->coop->settings()->first()->alert_state['gas']);
    }

    public function test_delayed_notification_exposes_original_event_time_without_rewriting_created_at(): void
    {
        $event = app(EventRecorder::class)->record($this->coop, 'high_gas_level', 'critical', 'Gas', 'ADC event', ['source' => 'gas', 'sample_at' => now()->subSeconds(10)->toISOString()]);
        $occurred = $event->occurred_at->toISOString();
        $this->travel(60)->seconds();
        $this->admin->notifications()->where('system_event_id', $event->id)->update(['created_at' => now()]);
        $row = $this->asUser($this->admin)->getJson('/api/v1/notifications')->assertOk()->json('data.0');
        $this->assertSame($occurred, $row['occurred_at']);
        $this->assertSame($occurred, $row['system_event']['occurred_at']);
        $this->assertSame(now()->toISOString(), $row['created_at']);
        $this->assertSame($event->id, $row['system_event_id']);
        $this->getJson('/api/v1/notifications')->assertOk();
        $this->assertDatabaseCount('system_events', 1);
    }

    public function test_five_dht_batch_diagnostics_and_no_average_for_new_partial(): void
    {
        $values = array_map(fn ($id) => ['sensor_identifier' => $id, 'value' => 28], SensorCatalog::indoorIdentifiers());
        $this->ingest('complete', ['readings' => $values]);
        $row = $this->latest()['indoor_temperature'];
        $this->assertSame(28.0, $row['average']);
        $this->assertTrue($row['complete']);
        $this->assertSame(0.0, $row['data_age_seconds']);
        $this->travel(1)->seconds();
        $this->ingest('partial', ['readings' => [$values[0]]]);
        $row = $this->latest()['indoor_temperature'];
        $this->assertNull($row['average']);
        $this->assertSame('inconsistent_batch', $row['unavailable_reason']);
        $this->assertSame(now()->toISOString(), $row['last_sensor_at']);
        $this->travel(301)->seconds();
        $this->assertCount(5, $this->latest()['indoor_temperature']['stale_sensors']);
    }

    public function test_read_endpoints_preserve_contracts_without_creating_duplicate_events(): void
    {
        $this->readings();
        $this->asUser($this->admin);
        $base = "/api/v1/coops/{$this->coop->id}/";
        $paths = ['sensors/latest?schema_version=2', 'devices', 'events', 'lighting?schema_version=2', 'integration/v2/monitoring', 'integration/v2/configuration', 'integration/v2/deliveries', 'integration/v2/notifications'];
        $events = $this->coop->events()->count();
        foreach ([...array_map(fn ($path) => $base.$path, $paths), '/api/v1/notifications'] as $url) {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $start = hrtime(true);
            $this->getJson($url)->assertOk();
            $duration = round((hrtime(true) - $start) / 1_000_000, 2);
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();
            fwrite(STDERR, "\nLocal endpoint $url: {$duration}ms, $queries queries\n");
        }
        $this->assertSame($events, $this->coop->events()->count());
        $this->postJson($base.'lighting/commands', ['state' => 'on'])->assertStatus(409);
    }

    public function test_aggregation_query_budget_for_latest_valid_samples(): void
    {
        $this->readings();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->latest();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();
        fwrite(STDERR, "\nAggregation queries: $count\n");
        $this->assertLessThanOrEqual(24, $count);
    }

    public function test_opt_in_timing_logs_only_allowlisted_metadata(): void
    {
        Log::spy();
        $url = "/api/v1/coops/{$this->coop->id}/sensors/latest";
        $this->asUser($this->user)->getJson($url)->assertOk()->assertHeaderMissing('X-Monitoring-Duration-Ms');
        config(['monitoring.timing_diagnostics' => true]);
        $this->getJson($url.'?token=never-log-this')->assertOk()->assertHeader('X-Monitoring-Duration-Ms');
        Log::shouldHaveReceived('info')->with('Monitoring request timing.', \Mockery::on(function ($context) {
            $this->assertSame(['route', 'status', 'duration_ms', 'completed_at'], array_keys($context));
            $this->assertStringNotContainsString('never-log-this', json_encode($context));
            $this->assertStringContainsString('{coop}', $context['route']);

            return true;
        }))->once();
        $this->ingest('timing', ['readings' => [['sensor_identifier' => 'gas_adc', 'value' => 1041]]]);
        Log::shouldHaveReceived('info')->with('MQTT ingestion timing.', \Mockery::on(function ($context) {
            $this->assertSame(['outcome', 'duration_ms', 'received_at', 'transaction_returned_at', 'outer_transaction_level'], array_keys($context));
            $this->assertSame('accepted', $context['outcome']);

            return true;
        }))->once();
    }

    public function test_notification_event_eager_loading_has_bounded_queries_and_rejects_cross_coop_link(): void
    {
        for ($i = 0; $i < 10; $i++) {
            app(EventRecorder::class)->record($this->coop, 'high_gas_level', 'critical', 'Gas', 'Gas', ['source' => 'gas']);
        }
        $this->asUser($this->user);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->getJson('/api/v1/notifications?per_page=1')->assertOk();
        $one = count(DB::getQueryLog());
        DB::flushQueryLog();
        $this->getJson('/api/v1/notifications?per_page=20')->assertOk()->assertJsonCount(10, 'data');
        $many = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertLessThanOrEqual($one + 1, $many);
        $wrong = app(EventRecorder::class)->record($this->otherCoop, 'high_gas_level', 'critical', 'Private', 'Private', ['source' => 'gas']);
        $this->user->notifications()->latest('id')->first()->update(['system_event_id' => $wrong->id]);
        $this->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('data.0.system_event', null)->assertJsonPath('data.0.occurred_at', null);
    }
}
