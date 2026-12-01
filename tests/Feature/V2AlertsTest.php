<?php

namespace Tests\Feature;

use App\Models\SystemEvent;
use App\Services\Integration\V2\Alerts;
use App\Services\Integration\V2\Boundary;
use App\Services\Integration\V2\Dispatcher;
use App\Services\Integration\V2\Monitor;
use App\Services\Push\FakePushProvider;
use App\Services\Push\PushDispatcher;
use App\Services\Push\PushProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\V2TestCase;

class V2AlertsTest extends V2TestCase
{
    private function events(string $suffix)
    {
        return SystemEvent::where('event_type', 'like', 'phase8_4_v2_%')->get()
            ->filter(fn ($e) => str_ends_with($e->metadata['signal'], ':'.$suffix))->values();
    }

    public function test_warning_requires_30_seconds_distinct_fresh_samples_then_dedup_and_recovery(): void
    {
        $this->stage();
        $this->batch(26.5, 71);
        $this->travel(15)->seconds();
        $this->batch(26.5, 71);
        $this->assertCount(0, $this->events('temperature'));
        $this->travel(15)->seconds();
        $this->batch(26.5, 71);
        $this->assertCount(1, $this->events('temperature'));
        $this->assertCount(1, $this->events('humidity'));
        $this->assertSame('warning', $this->events('temperature')[0]->severity);
        $this->assertSame('sensor', $this->events('temperature')[0]->metadata['measurement_origin']);
        for ($i = 0; $i < 4; $i++) {
            $this->travel(15)->seconds();
            $this->batch(26.5, 71);
        }
        $this->assertCount(1, $this->events('temperature'));
        for ($i = 0; $i < 3; $i++) {
            $this->travel(15)->seconds();
            $this->batch(28, 60);
        }
        $this->assertCount(2, $this->events('temperature'));
        $this->assertSame('phase8_4_v2_recovery', $this->events('temperature')[1]->event_type);
        $this->assertCount(2, $this->events('humidity'));
    }

    public function test_polling_stale_partial_and_out_of_order_data_cannot_satisfy_sustained_or_recovery(): void
    {
        $this->stage();
        $this->batch(29.5, 44);
        $this->travel(20)->seconds();
        app(Alerts::class)->evaluate($this->coop);
        $this->travel(11)->seconds();
        app(Alerts::class)->evaluate($this->coop);
        $this->assertCount(0, $this->events('temperature'));
        $this->assertCount(0, $this->events('humidity'));
        $this->batch(29.5, 44);
        $this->travel(15)->seconds();
        $this->batch(values: ['indoor_dht22_1' => 29.5, 'indoor_dht22_1_humidity' => 44]);
        $this->travel(15)->seconds();
        $this->batch(29.5, 44);
        $this->travel(15)->seconds();
        $this->batch(29.5, 44);
        $this->assertCount(0, $this->events('temperature'));
        $this->travel(15)->seconds();
        $this->batch(29.5, 44);
        $this->assertCount(1, $this->events('temperature'));
        $this->travel(31)->seconds();
        app(Alerts::class)->evaluate($this->coop);
        $this->assertCount(1, $this->events('temperature')); // No recovery from absence.
        $this->assertSame('high_warning', DB::table('v2_alert_states')->where('signal', "device:{$this->device->id}:temperature")->value('state'));
    }

    public function test_critical_temperature_rejects_single_glitch_and_requires_second_coherent_batch(): void
    {
        $this->stage();
        $this->batch(31);
        $this->assertCount(0, $this->events('temperature'));
        $this->travel(1)->seconds();
        $this->batch(28);
        $this->travel(1)->seconds();
        $this->batch(25);
        $this->assertCount(0, $this->events('temperature'));
        $this->travel(1)->seconds();
        $this->batch(25);
        $this->assertCount(1, $this->events('temperature'));
        $this->assertSame('critical', $this->events('temperature')[0]->severity);
        $this->travel(1)->seconds();
        $this->batch(25);
        $this->assertCount(1, $this->events('temperature'));
    }

    public function test_future_invalid_and_foreign_sensor_batches_never_create_temperature_alerts(): void
    {
        $this->stage();
        $this->batch(31);
        $this->travel(1)->seconds();
        DB::table('sensor_readings')->where('sensor_identifier', 'indoor_dht22_1')->update(['unit' => 'adc']);
        app(Alerts::class)->evaluate($this->coop);
        $this->travel(1)->seconds();
        $this->batch(31);
        $this->assertCount(0, $this->events('temperature'));
        $latest = DB::table('sensor_readings')->where('sensor_identifier', 'indoor_dht22_2')->max('id');
        DB::table('sensor_readings')->where('id', $latest)->update(['recorded_at' => now()->addDay()]);
        app(Alerts::class)->evaluate($this->coop);
        $this->assertCount(0, $this->events('temperature'));
        DB::table('sensor_readings')->where('sensor_type', 'indoor_temperature')->update(['device_id' => $this->outdoor->id]);
        app(Alerts::class)->evaluate($this->coop);
        $this->assertCount(0, $this->events('temperature'));
    }

    public function test_simulated_nh3_is_explicitly_labeled_adc_never_triggers_ppm_and_recovery_has_cooldown(): void
    {
        $this->stage();
        $this->batch(); // Includes real MQ135 ADC 4095; never a simulated PPM event.
        $this->assertCount(0, $this->events('simulated_nh3'));
        $sample = fn ($value) => ['source' => 'simulated_nh3_ppm', 'unit' => 'ppm', 'value' => $value, 'recorded_at' => Boundary::stamp()];
        $this->reject(fn () => app(Alerts::class)->simulatedGas($this->coop, $this->device, array_replace($sample(15), ['source' => 'MQ135', 'unit' => 'adc'])));
        app(Alerts::class)->simulatedGas($this->coop, $this->device, $sample(10));
        app(Alerts::class)->simulatedGas($this->coop, $this->device, $sample(10));
        $this->assertCount(1, $this->events('simulated_nh3'));
        $this->travel(1)->seconds();
        app(Alerts::class)->simulatedGas($this->coop, $this->device, $sample(15));
        $this->assertCount(2, $this->events('simulated_nh3')); // Escalation bypasses cooldown.
        $event = $this->events('simulated_nh3')[1];
        $this->assertSame('simulation', $event->metadata['measurement_origin']);
        $this->assertStringContainsString('[SIMULASI]', $event->description);
        for ($i = 0; $i < 3; $i++) {
            $this->travel(15)->seconds();
            app(Alerts::class)->simulatedGas($this->coop, $this->device, $sample(8));
        }
        $this->assertCount(3, $this->events('simulated_nh3'));
        $this->travel(1)->seconds();
        app(Alerts::class)->simulatedGas($this->coop, $this->device, $sample(10));
        $this->assertCount(3, $this->events('simulated_nh3')); // Recurrence cooldown.
        for ($i = 0; $i < 4; $i++) {
            $this->travel(15)->seconds();
            app(Alerts::class)->simulatedGas($this->coop, $this->device, $sample(10));
        }
        $this->assertCount(4, $this->events('simulated_nh3'));
        config(['integration_v2.simulation' => false]);
        $this->reject(fn () => app(Alerts::class)->simulatedGas($this->coop, $this->device, $sample(15)));
    }

    public function test_config_rejection_ack_timeout_offline_unknown_and_recovery_are_deduplicated(): void
    {
        $row = $this->stage();
        app(Dispatcher::class)->dispatch($row->id);
        $this->travel(30)->seconds();
        app(Alerts::class)->evaluate($this->coop);
        $this->assertCount(1, $this->events('ack_timeout'));
        $this->assertCount(1, $this->events('actuator_unknown'));
        $this->feedback($this->wire('ack', 1, ['status' => 'rejected']));
        $this->travel(1)->seconds();
        app(Alerts::class)->evaluate($this->coop);
        $this->assertCount(1, $this->events('configuration_failed'));
        $this->device->update(['connection_status' => 'offline']);
        $this->travel(1)->seconds();
        app(Alerts::class)->evaluate($this->coop);
        $this->assertCount(1, $this->events('offline'));
        app(Alerts::class)->evaluate($this->coop);
        $this->assertCount(1, $this->events('offline'));
        $new = $this->stage([], 1);
        $this->batch(); // Valid telemetry restores legacy heartbeat, not GPIO report.
        app(Dispatcher::class)->dispatch($new->id);
        $this->feedback($this->wire('ack', 2));
        $this->feedback($this->wire('report', 3, ['states' => ['heater' => false, 'light' => false, 'cooling_fan' => false, 'exhaust_fan' => false]]));
        $this->travel(1)->seconds();
        app(Alerts::class)->evaluate($this->coop);
        $this->assertCount(2, $this->events('offline'));
        $this->assertCount(2, $this->events('configuration_failed'));
        $this->assertCount(2, $this->events('actuator_unknown'));
        $this->travel(30)->seconds();
        $monitor = app(Monitor::class)->device($this->device->fresh());
        $this->assertSame('stale', $monitor['actuators']['heater']['status']);
        $this->assertNull($monitor['actuators']['heater']['gpio_reported']);
    }

    public function test_notification_history_is_user_scoped_and_existing_push_remains_blocked_until_fake_acceptance(): void
    {
        $this->asUser($this->user)->postJson('/api/v1/push/tokens', ['installation_id' => (string) Str::uuid(),
            'platform' => 'android', 'token' => 'synthetic-v2-test-token'])->assertSuccessful();
        $sample = ['source' => 'simulated_nh3_ppm', 'unit' => 'ppm', 'value' => 10, 'recorded_at' => Boundary::stamp()];
        app(Alerts::class)->simulatedGas($this->coop, $this->device, $sample);
        $this->assertDatabaseHas('push_deliveries', ['status' => 'blocked', 'reason' => 'provider_unverified']);
        $this->getJson($this->uri('notifications'))->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.system_event.metadata.measurement_origin', 'simulation');
        $this->asUser($this->outsider)->getJson($this->uri('notifications'))->assertForbidden();
        $provider = new FakePushProvider;
        $this->app->instance(PushProvider::class, $provider);
        config(['integration.simulation' => true]);
        $this->travel(1)->seconds();
        $sample['recorded_at'] = Boundary::stamp();
        $sample['value'] = 15;
        app(Alerts::class)->simulatedGas($this->coop, $this->device, $sample);
        app(PushDispatcher::class)->run();
        $this->assertCount(1, $provider->messages);
        $this->assertDatabaseHas('push_deliveries', ['status' => 'provider_accepted']);
        $this->assertDatabaseMissing('push_deliveries', ['status' => 'mobile_delivered']);
    }

    public function test_unconfigured_or_disabled_v2_alerts_do_not_change_legacy_events(): void
    {
        $this->batch(31);
        $this->travel(1)->seconds();
        $this->batch(31);
        $this->assertCount(0, $this->events('temperature'));
        $this->stage();
        config(['integration_v2.notifications_enabled' => false]);
        $this->travel(1)->seconds();
        $this->batch(31);
        $this->travel(1)->seconds();
        $this->batch(31);
        $this->assertCount(0, $this->events('temperature'));
    }
}
