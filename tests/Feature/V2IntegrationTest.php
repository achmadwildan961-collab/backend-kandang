<?php

namespace Tests\Feature;

use App\Jobs\DrainV2Integrations;
use App\Services\Firmware\V2\Contract;
use App\Services\Integration\V2\Boundary;
use App\Services\Integration\V2\Dispatcher;
use App\Services\Integration\V2\Display;
use App\Services\Integration\V2\Feedback;
use App\Services\Integration\V2\Lighting;
use App\Services\Integration\V2\Monitor;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\V2TestCase;

class V2IntegrationTest extends V2TestCase
{
    public function test_default_gates_cas_and_invalid_configuration_preserve_v1(): void
    {
        config(['integration_v2.simulation' => false]);
        $before = $this->coop->settings->toArray();
        $input = ['device_identifier' => $this->device->device_identifier, 'expected_config_version' => 0, 'ttl_seconds' => 3600, 'settings' => $this->settingsV2()];
        $this->asUser($this->admin)->putJson($this->uri('configuration'), $input)->assertOk()->assertJsonPath('data.configuration.config_version', 1);
        $this->assertDatabaseHas('v2_deliveries', ['status' => 'blocked']);
        $this->putJson($this->uri('configuration'), $input)->assertConflict();
        $input['expected_config_version'] = 1;
        $input['settings']['physical_outputs_enabled'] = true;
        $this->putJson($this->uri('configuration'), $input)->assertUnprocessable();
        $this->assertDatabaseCount('v2_configurations', 1);
        $this->assertSame($before, $this->coop->settings()->first()->toArray());
        config(['integration_v2.simulation' => true]);
        $this->assertSame('skipped', app(Dispatcher::class)->dispatch(DB::table('v2_deliveries')->value('id')));
        $this->assertSame([], $this->transport->messages);
        Bus::assertNotDispatched(DrainV2Integrations::class);
    }

    public function test_transaction_rollback_never_publishes_and_commit_dispatches_valid_immutable_snapshot(): void
    {
        DB::beginTransaction();
        $row = $this->stage();
        $this->assertSame('uncommitted', app(Dispatcher::class)->dispatch($row->id));
        DB::rollBack();
        $this->assertDatabaseCount('v2_configurations', 0);
        $this->assertDatabaseCount('v2_deliveries', 0);
        $this->assertSame([], $this->transport->messages);
        $row = $this->stage();
        $this->assertSame('published', app(Dispatcher::class)->dispatch($row->id));
        $message = $this->transport->messages[0];
        app(Contract::class)->validate('config', $message['payload']);
        $this->assertTrue($message['retained']);
        $this->assertSame(Boundary::topic($this->device, 'config'), $message['topic']);
        $this->assertSame(json_decode($row->payload, true), $message['payload']);
        $this->assertNull(DB::table('v2_deliveries')->find($row->id)->applied_at);
    }

    public function test_real_after_commit_job_executes_only_after_outer_commit_and_not_rollback(): void
    {
        Bus::swap($this->app->make(\Illuminate\Bus\Dispatcher::class));
        DB::beginTransaction();
        $this->stage();
        $this->assertSame([], $this->transport->messages);
        DB::rollBack();
        $this->assertSame([], $this->transport->messages);
        DB::beginTransaction();
        $this->stage();
        $this->assertSame([], $this->transport->messages);
        DB::commit();
        $this->assertCount(1, $this->transport->messages);
    }

    public function test_config_ack_report_are_distinct_idempotent_and_interlocked(): void
    {
        $row = $this->stage();
        $this->reject(fn () => $this->feedback($this->wire()));
        app(Dispatcher::class)->dispatch($row->id);
        $this->feedback($this->wire('ack', 1, ['status' => 'acknowledged']));
        $this->assertDatabaseHas('v2_deliveries', ['status' => 'acknowledged', 'applied_at' => null]);
        $ack = $this->wire('ack', 2);
        $this->feedback($ack);
        $this->assertSame('duplicate', $this->feedback(array_reverse($ack, true)));
        $this->assertDatabaseCount('v2_reports', 0);
        $bad = $this->wire('report', 3, ['states' => ['heater' => true, 'light' => false, 'cooling_fan' => true, 'exhaust_fan' => false]]);
        $this->reject(fn () => $this->feedback($bad));
        $this->feedback($this->wire('report', 3));
        $monitor = app(Monitor::class)->device($this->device->fresh());
        $this->assertTrue($monitor['online']);
        foreach ($monitor['actuators'] as $state) {
            $this->assertNull($state['gpio_reported']);
            $this->assertNull($state['acknowledged']);
            $this->assertFalse($state['physical_verified']);
        }
        $this->reject(fn () => $this->feedback($this->wire('ack', 4, ['status' => 'acknowledged'])));
    }

    public function test_retained_scope_hash_sequence_message_collision_expiry_and_retired_boot_rejected(): void
    {
        $this->applied();
        $wire = $this->wire('report', 2);
        $this->reject(fn () => $this->feedback($wire, true));
        $this->reject(fn () => $this->feedback(array_replace($wire, ['coop_id' => $this->otherCoop->id])));
        $this->reject(fn () => $this->feedback(array_replace($wire, ['sequence' => 1])));
        $this->reject(fn () => $this->feedback($this->wire('ack', 2, ['payload_hash' => str_repeat('0', 64)])));
        $this->reject(fn () => $this->feedback(array_replace($wire, ['sent_at' => now()->subSeconds(30)->format('Y-m-d\TH:i:s\Z')])));
        $this->reject(fn () => $this->feedback(array_replace($wire, ['sent_at' => now()->addSecond()->format('Y-m-d\TH:i:s\Z')])));
        $this->feedback($wire);
        $this->reject(fn () => $this->feedback(array_replace($wire, ['sequence' => 3])));
        $seen = $this->device->fresh()->last_seen_at;
        $this->travel(1)->seconds();
        $this->assertSame('duplicate', $this->feedback($wire));
        $this->assertTrue($seen->eq($this->device->fresh()->last_seen_at));
        app(Feedback::class)->openSession($this->device, (string) Str::uuid());
        $this->reject(fn () => $this->feedback($wire));
        $this->reject(fn () => app(Feedback::class)->openSession($this->device, $this->boot));
        $this->assertDatabaseCount('v2_reports', 0);
    }

    public function test_connect_is_not_online_and_reboot_resyncs_config_never_commands(): void
    {
        $this->assertFalse(app(Monitor::class)->device($this->device)['online']);
        $row = $this->applied(['lighting_mode' => 'manual']);
        $command = app(Lighting::class)->manual($this->device, $this->admin, (string) Str::uuid(), 1, true, 30);
        app(Dispatcher::class)->dispatch($command->id);
        $newBoot = (string) Str::uuid();
        app(Feedback::class)->openSession($this->device, $newBoot);
        $this->assertDatabaseHas('v2_deliveries', ['id' => $command->id, 'status' => 'failed', 'reason' => 'boot_changed']);
        $this->assertDatabaseHas('v2_deliveries', ['id' => $row->id, 'status' => 'pending', 'applied_at' => null]);
        $this->assertFalse(app(Monitor::class)->device($this->device)['online']);
        $this->assertSame('published', app(Dispatcher::class)->dispatch($row->id));
        $this->assertSame($this->transport->messages[0]['payload'], $this->transport->messages[2]['payload']);
    }

    public function test_retry_budget_lease_recovery_expiry_and_supersession(): void
    {
        $row = $this->stage();
        $this->transport->failures = 3;
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame('retry', app(Dispatcher::class)->dispatch($row->id));
            $this->travel(5)->seconds();
        }
        $this->assertSame('failed', app(Dispatcher::class)->dispatch($row->id));
        $next = $this->stage([], 1);
        DB::table('v2_deliveries')->where('id', $next->id)->update(['lease_token' => (string) Str::uuid(), 'lease_until' => now()->addSeconds(10)]);
        $this->assertSame('skipped', app(Dispatcher::class)->dispatch($next->id));
        $this->travel(11)->seconds();
        $this->assertSame('published', app(Dispatcher::class)->dispatch($next->id));
        $latest = $this->stage([], 2, 1);
        $this->assertDatabaseHas('v2_deliveries', ['id' => $next->id, 'reason' => 'superseded']);
        $this->travel(1)->seconds();
        $this->assertSame('expired', app(Dispatcher::class)->dispatch($latest->id));
    }

    public function test_manual_light_auth_ttl_idempotency_non_retained_and_no_thermal_commands(): void
    {
        $this->applied(['lighting_mode' => 'manual']);
        $input = ['device_identifier' => $this->device->device_identifier, 'request_id' => (string) Str::uuid(), 'config_version' => 1, 'desired_state' => true, 'ttl_seconds' => 30];
        $this->asUser($this->user)->postJson($this->uri('light/commands'), $input)->assertForbidden();
        $this->asUser($this->admin)->postJson($this->uri('light/commands'), $input + ['retained' => true])->assertUnprocessable();
        $this->postJson($this->uri('light/commands'), $input + ['actuator' => 'heater'])->assertUnprocessable();
        $result = $this->postJson($this->uri('light/commands'), $input)->assertAccepted()->json('data');
        $this->postJson($this->uri('light/commands'), $input)->assertAccepted()->assertJsonPath('data.id', $result['id']);
        $this->postJson($this->uri('light/commands'), array_replace($input, ['desired_state' => false]))->assertUnprocessable();
        $this->postJson($this->uri('light/commands'), array_replace($input, ['request_id' => (string) Str::uuid()]))->assertStatus(429);
        $this->assertSame('published', app(Dispatcher::class)->dispatch($result['id']));
        $message = $this->transport->messages[1];
        app(Contract::class)->validate('light-command', $message['payload']);
        $this->assertFalse($message['retained']);
        $status = $this->getJson($this->uri('monitoring'))->assertOk()->json('data.devices.0.actuators.light');
        $this->assertTrue($status['requested']);
        $this->assertNull($status['acknowledged']);
        $this->assertNull($status['gpio_reported']);
        $this->travel(31)->seconds();
        $this->postJson($this->uri('light/commands'), $input)->assertAccepted()->assertJsonPath('data.expired', true);
        $this->assertNull(app(Monitor::class)->device($this->device)['actuators']['light']['requested']);
        $this->assertCount(2, $this->transport->messages);
    }

    public function test_revoked_admin_and_reassigned_device_cannot_publish(): void
    {
        $this->applied(['lighting_mode' => 'manual']);
        $command = app(Lighting::class)->manual($this->device, $this->admin, (string) Str::uuid(), 1, false, 30);
        $this->admin->update(['status' => 'inactive']);
        $this->assertSame('failed', app(Dispatcher::class)->dispatch($command->id));
        $report = $this->wire('report', 2);
        $this->device->update(['coop_id' => $this->otherCoop->id]);
        $this->reject(fn () => $this->feedback($report));
        $this->assertCount(1, $this->transport->messages);
    }

    public function test_read_scope_authentication_and_public_legacy_command_remain_safe(): void
    {
        $this->getJson($this->uri('monitoring'))->assertUnauthorized();
        foreach (['configuration', 'monitoring', 'deliveries', 'notifications'] as $path) {
            $this->asUser($this->outsider)->getJson($this->uri($path))->assertForbidden();
            $this->asUser($this->user)->getJson($this->uri($path))->assertOk();
        }
        $input = ['device_identifier' => $this->device->device_identifier, 'expected_config_version' => 0, 'ttl_seconds' => 3600, 'settings' => $this->settingsV2()];
        $this->asUser($this->user)->putJson($this->uri('configuration'), $input)->assertForbidden();
        $this->asUser($this->admin)->postJson("/api/v1/coops/{$this->coop->id}/actuator/commands", [])->assertConflict();
        config(['integration_v2.simulation' => false]);
        $this->postJson($this->uri('light/commands'), ['device_identifier' => $this->device->device_identifier,
            'request_id' => (string) Str::uuid(), 'config_version' => 1, 'desired_state' => false, 'ttl_seconds' => 30])->assertConflict();
        $this->reject(fn () => app(Feedback::class)->openSession($this->device, (string) Str::uuid()));
    }

    public function test_auto_lux_hysteresis_and_display_follow_actual_contract_without_adc_conversion(): void
    {
        $this->applied();
        $this->batch();
        $this->batch(values: ['outdoor_temperature' => 27.5, 'outdoor_humidity' => 60, 'outdoor_light_lux' => 40], device: $this->outdoor);
        $light = app(Lighting::class)->automatic($this->device);
        $this->assertNotNull($light);
        $this->assertTrue(json_decode($light->payload, true)['desired_state']);
        $display = app(Display::class)->stage($this->outdoor);
        $row = DB::table('v2_deliveries')->find($display);
        $wire = json_decode($row->payload, true);
        app(Contract::class)->validate('display', $wire);
        $this->assertSame(28, $wire['temperatures']['indoor']['value']);
        $this->assertSame(27.5, $wire['temperatures']['outdoor']['value']);
        app(Dispatcher::class)->dispatch($display);
        $this->assertFalse($this->transport->messages[1]['retained']);
        $this->travel(10)->seconds();
        $this->batch(values: ['outdoor_light_lux' => 100], device: $this->outdoor);
        $held = app(Lighting::class)->automatic($this->device);
        $this->assertTrue(json_decode($held->payload, true)['desired_state']);
        $this->travel(31)->seconds();
        $this->assertNull(app(Lighting::class)->automatic($this->device));
        $stale = app(Display::class)->stage($this->outdoor);
        $this->assertNull(json_decode(DB::table('v2_deliveries')->find($stale)->payload, true)['temperatures']['indoor']['value']);
    }
}
