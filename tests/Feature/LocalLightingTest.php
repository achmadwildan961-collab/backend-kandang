<?php

namespace Tests\Feature;

use App\Services\Firmware\StagingMqttClient;
use App\Services\Integration\CanonicalPayload;
use App\Services\Integration\Live\Envelope;
use App\Services\Integration\Live\Factory;
use App\Services\Integration\Live\Receiver;
use App\Services\Integration\LocalLighting\Contract;
use App\Services\Integration\LocalLighting\Control;
use App\Services\Integration\LocalLighting\Ingress;
use App\Services\Integration\LocalLighting\Policy;
use App\Services\Integration\LocalLighting\Projection;
use App\Services\Integration\V2\Boundary;
use App\Services\Integration\V2\Configuration;
use App\Services\Integration\V2\Dispatcher;
use App\Services\Integration\V2\Lighting;
use App\Services\Integration\V21\Ingress as SessionIngress;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use Tests\V2TestCase;

class LocalLightingTest extends V2TestCase
{
    private int $sequence = 1;

    private array $sent = [];

    private bool $signed = false;

    private function ready(): void
    {
        config(['local_lighting.enabled' => true, 'local_lighting.devices' => [$this->device->device_identifier => [
            'coop_id' => $this->coop->id, 'contract' => Contract::MARKER, 'firmware_sha256' => str_repeat('c', 64),
            'review_reference' => 'SIMULATOR ONLY', 'expires_at' => now()->addHour()->format('Y-m-d\TH:i:s\Z')]]]);
        $this->hello();
        $this->receive($this->reportWire());
    }

    private function hello(): void
    {
        $w = ['schema_version' => 2, 'contract' => 'phase8_4_demo_v2_1', 'kind' => 'session_hello', 'coop_id' => $this->coop->id,
            'device_identifier' => $this->device->device_identifier, 'message_id' => (string) Str::uuid(), 'boot_id' => $this->boot,
            'sequence' => 1, 'sent_at' => Boundary::stamp(), 'expires_at' => now()->addSeconds(30)->format('Y-m-d\TH:i:s\Z')];
        if ($this->signed) {
            $this->signedReceive($w, 'session/hello');
        } else {
            app(SessionIngress::class)->ingest($this->device, SessionIngress::topic($this->device, 'session-hello'), $w);
        }
        $this->sequence = 1;
    }

    private function reportWire(array $extra = []): array
    {
        return array_replace(['schema_version' => 1, 'contract' => Contract::MARKER, 'kind' => 'lighting_report',
            'coop_id' => $this->coop->id, 'device_identifier' => $this->device->device_identifier, 'message_id' => (string) Str::uuid(),
            'boot_id' => $this->boot, 'sequence' => ++$this->sequence, 'lighting_revision' => app(Control::class)->state($this->device)?->lighting_revision ?? 1,
            'sent_at' => Boundary::stamp(), 'expires_at' => now()->addSeconds(30)->format('Y-m-d\TH:i:s\Z'), 'mode' => 'auto',
            'authority' => 'local_auto', 'last_request_id' => null, 'override_expires_at' => null, 'feedback_kind' => 'gpio', 'gpio_state' => null,
            'physical_verified' => false], $extra);
    }

    private function receive(array $wire, bool $retained = false): string
    {
        if ($this->signed) {
            return $this->signedReceive($wire, $wire['kind'] === 'lighting_ack' ? 'actuator/ack' : 'actuator/status', $retained);
        }

        return app(Ingress::class)->ingest($this->device, Boundary::topic($this->device, $wire['kind'] === 'lighting_ack' ? 'lighting-ack' : 'report'), $wire, $retained);
    }

    private function ackWire(object $row, array $extra = []): array
    {
        $w = json_decode($row->payload, true);

        return array_replace(['schema_version' => 1, 'contract' => Contract::MARKER, 'kind' => 'lighting_ack', 'coop_id' => $this->coop->id,
            'device_identifier' => $this->device->device_identifier, 'message_id' => (string) Str::uuid(), 'request_id' => $row->message_id,
            'boot_id' => $this->boot, 'sequence' => ++$this->sequence, 'lighting_revision' => $w['lighting_revision'],
            'sent_at' => Boundary::stamp(), 'expires_at' => $w['expires_at'], 'mode' => $w['mode'], 'status' => 'accepted', 'reason' => null, 'gpio_state' => null], $extra);
    }

    private function modePayload(string $mode = 'manual', int $revision = 1): array
    {
        return ['protocol' => Contract::MARKER, 'device_identifier' => $this->device->device_identifier, 'request_id' => (string) Str::uuid(),
            'lighting_mode' => $mode, 'expected_lighting_revision' => $revision, 'ttl_seconds' => 30];
    }

    private function commandPayload(bool $desired = true, int $revision = 2): array
    {
        return ['protocol' => Contract::MARKER, 'device_identifier' => $this->device->device_identifier, 'request_id' => (string) Str::uuid(),
            'lighting_revision' => $revision, 'desired_state' => $desired, 'ttl_seconds' => 30];
    }

    private function manual(): object
    {
        $this->asUser($this->admin)->putJson($this->uri('light/mode'), $this->modePayload())->assertStatus(202)
            ->assertJsonPath('data.lighting_revision', 2)->assertJsonPath('data.applied_mode', null);
        $row = DB::table('v2_deliveries')->where('kind', 'lighting-mode')->latest('id')->first();
        $this->assertSame('published', app(Dispatcher::class)->dispatch($row->id));
        $this->assertSame('accepted', $this->receive($this->ackWire($row)));

        return $row;
    }

    public function test_mode_on_off_auto_and_independent_revision_do_not_touch_thermal_config(): void
    {
        $legacy = $this->stage();
        $before = app(Configuration::class)->current($this->device);
        $this->ready();
        $this->assertSame('failed', app(Dispatcher::class)->dispatch($legacy->id));
        $this->assertNull(app(Lighting::class)->automatic($this->device));
        $this->reject(fn () => $this->stage());
        $this->reject(fn () => app(Lighting::class)->manual($this->device, $this->admin, (string) Str::uuid(), 1, true, 30));
        $mode = $this->manual();
        $this->getJson($this->uri('light'))->assertJsonPath('data.capabilities.manual_commands', true)
            ->assertJsonPath('data.capabilities.manual_physical_control', false)->assertJsonPath('data.capabilities.local_auto_resume_supported', false)
            ->assertJsonPath('data.configuration.version', null)->assertJsonPath('data.gpio_reported', null);
        foreach ([true, false] as $desired) {
            $this->travel(1)->seconds();
            $p = $this->commandPayload($desired);
            $response = $this->postJson($this->uri('light/commands'), $p)->assertStatus(202);
            $row = DB::table('v2_deliveries')->find($response->json('data.id'));
            $wire = json_decode($row->payload, true);
            $this->assertSame($desired, $wire['desired_state']);
            $this->assertSame(json_decode($mode->payload, true)['expires_at'], $wire['expires_at']);
            $this->assertArrayNotHasKey('settings', $wire);
            $this->assertArrayNotHasKey('config_version', $wire);
            $this->assertSame('published', app(Dispatcher::class)->dispatch($row->id));
            $this->receive($this->ackWire($row));
            $this->getJson($this->uri('light'))->assertJsonPath('data.command.acknowledged', $desired)->assertJsonPath('data.gpio_reported', null);
        }
        $this->travel(1)->seconds();
        $this->putJson($this->uri('light/mode'), $this->modePayload('auto', 2))->assertStatus(202)->assertJsonPath('data.lighting_revision', 3);
        $row = DB::table('v2_deliveries')->where('kind', 'lighting-mode')->latest('id')->first();
        $this->assertSame('published', app(Dispatcher::class)->dispatch($row->id));
        $this->receive($this->ackWire($row));
        $this->receive($this->reportWire(['last_request_id' => $row->message_id]));
        $this->getJson($this->uri('light'))->assertJsonPath('data.applied_mode', 'auto')->assertJsonPath('data.authority', 'local_auto')
            ->assertJsonPath('data.capabilities.manual_commands', false);
        $this->assertSame($before, app(Configuration::class)->current($this->device));
    }

    public function test_manual_off_signed_ack_and_gpio_are_separate_and_lease_expiry_is_not_fake_recovery(): void
    {
        $this->ready();
        $mode = $this->manual();
        $expires = json_decode($mode->payload, true)['expires_at'];
        $this->travel(1)->seconds();
        $row = app(Control::class)->command($this->device, $this->admin, (string) Str::uuid(), 2, false, 30);
        app(Dispatcher::class)->dispatch($row->id);
        $this->receive($this->ackWire($row));
        $r = $this->reportWire(['mode' => 'manual', 'authority' => 'remote_manual', 'override_expires_at' => $expires,
            'expires_at' => $expires, 'last_request_id' => $row->message_id, 'gpio_state' => false]);
        $this->receive($r); // Unit simulator only, never signed physical acceptance.
        $p = app(Projection::class)->snapshot($this->device);
        $this->assertSame(false, $p['gpio_reported']);
        $this->assertFalse($p['physical_verified']);
        $this->assertSame('manual', $p['applied_mode']);
        $this->travel(30)->seconds();
        $this->reject(fn () => $this->receive($r));
        $p = app(Projection::class)->snapshot($this->device);
        $this->assertNull($p['gpio_reported']);
        $this->assertNull($p['applied_mode']);
        $this->assertSame('expired', $p['command']['status']);
        $this->reject(fn () => app(Control::class)->command($this->device, $this->admin, (string) Str::uuid(), 2, true, 30));
        $this->receive($this->reportWire());
        $this->assertSame('local_auto', app(Projection::class)->snapshot($this->device)['authority']);
        $this->assertFalse(app(Projection::class)->snapshot($this->device)['capabilities']['manual_commands']);
    }

    public function test_duplicate_collision_cas_and_no_replay_after_reboot(): void
    {
        $this->ready();
        $p = $this->modePayload();
        $this->asUser($this->admin)->putJson($this->uri('light/mode'), $p)->assertStatus(202);
        $this->putJson($this->uri('light/mode'), $p)->assertStatus(202);
        $this->assertSame(1, DB::table('v2_deliveries')->count());
        $this->putJson($this->uri('light/mode'), array_replace($p, ['ttl_seconds' => 20]))->assertStatus(422);
        $this->putJson($this->uri('light/mode'), $this->modePayload())->assertStatus(409);
        $mode = DB::table('v2_deliveries')->first();
        app(Dispatcher::class)->dispatch($mode->id);
        $oldAck = $this->ackWire($mode);
        $this->receive($oldAck);
        $feedback = app(Control::class)->session($this->device)->last_feedback_at;
        $this->travel(1)->seconds();
        $this->assertSame('duplicate', $this->receive($oldAck));
        $this->assertSame($feedback, app(Control::class)->session($this->device)->last_feedback_at);
        $cmd = $this->commandPayload();
        $r = $this->postJson($this->uri('light/commands'), $cmd)->assertStatus(202);
        $this->postJson($this->uri('light/commands'), $cmd)->assertJsonPath('data.id', $r->json('data.id'));
        $this->postJson($this->uri('light/commands'), array_replace($cmd, ['desired_state' => false]))->assertStatus(422);
        $this->boot = (string) Str::uuid();
        $this->hello();
        $this->reject(fn () => $this->receive($oldAck));
        $this->assertSame('skipped', app(Dispatcher::class)->dispatch($r->json('data.id')));
        $this->receive($this->reportWire());
        $this->assertFalse(app(Projection::class)->snapshot($this->device)['capabilities']['manual_commands']);
        $this->postJson($this->uri('light/commands'), $cmd)->assertJsonPath('data.id', $r->json('data.id'));
        $this->assertDatabaseHas('v2_deliveries', ['id' => $r->json('data.id'), 'status' => 'failed', 'reason' => 'boot_changed']);
    }

    public function test_permissions_scopes_bad_types_unknown_fields_and_legacy_clients_fail_closed(): void
    {
        $this->ready();
        $this->asUser($this->user)->putJson($this->uri('light/mode'), $this->modePayload())->assertForbidden();
        $this->postJson($this->uri('light/commands'), $this->commandPayload())->assertForbidden();
        $this->asUser($this->outsider)->getJson($this->uri('light'))->assertForbidden();
        $p = $this->modePayload();
        $this->asUser($this->admin)->putJson($this->uri('light/mode'), array_replace($p, ['device_identifier' => $this->outdoor->device_identifier]))->assertNotFound();
        $this->putJson(str_replace('/coops/1/', '/coops/'.$this->otherCoop->id.'/', $this->uri('light/mode')), $p)->assertNotFound();
        $this->putJson($this->uri('light/mode'), $p + ['heater' => true])->assertStatus(422);
        $this->putJson($this->uri('light/mode'), ['device_identifier' => $this->device->device_identifier, 'lighting_mode' => 'manual', 'expected_config_version' => 1])->assertStatus(409);
        $this->postJson($this->uri('light/commands'), array_replace($this->commandPayload(), ['desired_state' => '1']))->assertStatus(422);
        $this->postJson($this->uri('light/commands'), $this->commandPayload(true, 1))->assertStatus(422); // AUTO, no lease
        config(['local_lighting.enabled' => false]);
        $this->putJson($this->uri('light/mode'), $p)->assertStatus(409);
        $this->assertTrue(Policy::owns($this->device));
        $this->assertNull(app(Lighting::class)->automatic($this->device));
    }

    public function test_stale_feedback_revoked_approval_session_expiry_and_unsent_ack_rejected(): void
    {
        $this->ready();
        $row = app(Control::class)->mode($this->device, $this->admin, (string) Str::uuid(), 1, 'manual', 30);
        $ack = $this->ackWire($row);
        $this->reject(fn () => $this->receive($ack));
        app(Dispatcher::class)->dispatch($row->id);
        $this->reject(fn () => $this->receive(array_replace($ack, ['mode' => 'auto'])));
        $this->reject(fn () => $this->receive(array_replace($ack, ['sequence' => 1])));
        $this->reject(fn () => $this->receive(array_replace($ack, ['expires_at' => now()->addSeconds(29)->format('Y-m-d\TH:i:s\Z')])));
        $this->receive($ack);
        $this->reject(fn () => $this->receive(array_replace($ack, ['status' => 'rejected', 'reason' => 'invalid'])));
        $this->travel(1)->seconds();
        $cmd = app(Control::class)->command($this->device, $this->admin, (string) Str::uuid(), 2, true, 30);
        DB::table('v2_sessions')->where('device_id', $this->device->id)->update(['enrolled_until' => now()]);
        $this->assertSame('failed', app(Dispatcher::class)->dispatch($cmd->id));
        $this->reject(fn () => $this->receive($this->reportWire()));
        $this->assertFalse(app(Projection::class)->snapshot($this->device)['capabilities']['mode_selection']);
    }

    public function test_rejected_ack_and_transport_retry_keep_failure_visible_and_never_fake_gpio(): void
    {
        $this->ready();
        $row = app(Control::class)->mode($this->device, $this->admin, (string) Str::uuid(), 1, 'manual', 30);
        $this->transport->failures = 1;
        $this->assertSame('retry', app(Dispatcher::class)->dispatch($row->id));
        $this->assertDatabaseHas('v2_deliveries', ['id' => $row->id, 'reason' => 'transport_retry']);
        $this->travel(config('integration_v2.retry_seconds'))->seconds();
        $this->assertSame('published', app(Dispatcher::class)->dispatch($row->id));
        $this->receive($this->ackWire($row, ['status' => 'rejected', 'reason' => 'physical_outputs_disabled']));
        $p = app(Projection::class)->snapshot($this->device);
        $this->assertSame('rejected', $p['mode_request']['status']);
        $this->assertNull($p['gpio_reported']);
        $this->assertFalse($p['capabilities']['manual_commands']);
        $this->assertSame('skipped', app(Dispatcher::class)->dispatch($row->id));
        $this->receive($this->reportWire());
    }

    public function test_schemas_fixtures_ttl_and_unknown_properties_are_strict(): void
    {
        foreach (glob(base_path('contracts/firmware/local_lighting_v1/fixtures/*.json')) as $file) {
            $w = json_decode(file_get_contents($file), true);
            app(Contract::class)->validate($w, strtotime('2026-12-08T10:00:02Z'));
            $this->addToAssertionCount(1);
            $this->reject(fn () => app(Contract::class)->validate($w + ['heater' => true]));
            $this->reject(fn () => app(Contract::class)->validate(array_replace($w, ['lighting_revision' => 0])));
            $this->reject(fn () => app(Contract::class)->validate($w, strtotime('2026-12-08T10:00:30Z')));
            $this->reject(fn () => app(Contract::class)->validate($w, strtotime('2026-12-08T09:59:59Z')));
            $this->reject(fn () => app(Contract::class)->validate(array_replace($w, ['expires_at' => '2026-12-08T10:01:00Z'])));
        }
    }

    public function test_lost_mode_can_reconcile_without_replaying_or_rewinding_revision(): void
    {
        $this->ready();
        $row = app(Control::class)->mode($this->device, $this->admin, (string) Str::uuid(), 1, 'manual', 30);
        app(Dispatcher::class)->dispatch($row->id); // No device ACK: packet may be lost.
        $this->travel(31)->seconds();
        $this->receive($this->reportWire(['lighting_revision' => 1]));
        $p = app(Projection::class)->snapshot($this->device);
        $this->assertSame(2, $p['lighting_revision']);
        $this->assertTrue($p['capabilities']['mode_selection']);
        $this->assertFalse($p['capabilities']['manual_commands']);
        $this->assertNull($p['applied_mode']);
        $this->assertSame('expired', app(Dispatcher::class)->dispatch($row->id));
        $new = app(Control::class)->mode($this->device, $this->admin, (string) Str::uuid(), 2, 'auto', 30);
        app(Dispatcher::class)->dispatch($new->id);
        $this->receive($this->ackWire($new));
        $this->receive($this->reportWire(['last_request_id' => $new->message_id]));
        $this->reject(fn () => $this->receive($this->reportWire(['lighting_revision' => 1])));
        $this->assertSame('auto', app(Projection::class)->snapshot($this->device)['applied_mode']);
    }

    public function test_stale_reports_future_revision_wrong_scope_and_revocation_fail_closed(): void
    {
        $this->ready();
        $r = $this->reportWire();
        $this->reject(fn () => $this->receive(array_replace($r, ['lighting_revision' => 99])));
        $this->reject(fn () => $this->receive(array_replace($r, ['coop_id' => $this->otherCoop->id])));
        $this->reject(fn () => $this->receive($r, true));
        $row = app(Control::class)->mode($this->device, $this->admin, (string) Str::uuid(), 1, 'manual', 30);
        $this->admin->update(['role' => 'user']);
        $this->assertSame('failed', app(Dispatcher::class)->dispatch($row->id));
        $this->assertSame([], array_filter($this->transport->messages, fn ($m) => ($m['payload']['contract'] ?? null) === Contract::MARKER));
        $this->travel(31)->seconds();
        $this->reject(fn () => $this->receive($r));
        $this->assertFalse(app(Projection::class)->snapshot($this->device)['online']);
        config(['local_lighting.devices.ESP32_DEVICE_A.expires_at' => Boundary::stamp()]);
        $this->reject(fn () => $this->receive($this->reportWire()));
        $this->assertFalse(Policy::approved($this->device));
    }

    public function test_expired_demo_configuration_has_no_authority_over_local_lighting(): void
    {
        $old = $this->stage([], 0, 1);
        $this->travel(2)->seconds();
        $this->ready();
        $this->manual();
        $this->assertSame('expired', app(Dispatcher::class)->dispatch($old->id));
        $this->assertSame(1, app(Configuration::class)->current($this->device)['config_version']);
    }

    public function test_failed_delivery_exhaustion_and_transaction_rollback_never_publish(): void
    {
        $this->ready();
        DB::beginTransaction();
        $row = app(Control::class)->mode($this->device, $this->admin, (string) Str::uuid(), 1, 'manual', 30);
        $this->assertSame('uncommitted', app(Dispatcher::class)->dispatch($row->id));
        DB::rollBack();
        $this->assertSame(1, app(Control::class)->state($this->device)->lighting_revision);
        $this->assertSame(0, DB::table('v2_deliveries')->count());
        $row = app(Control::class)->mode($this->device, $this->admin, (string) Str::uuid(), 1, 'manual', 30);
        DB::table('v2_deliveries')->where('id', $row->id)->update(['attempts' => config('integration_v2.max_attempts')]);
        $this->assertSame('failed', app(Dispatcher::class)->dispatch($row->id));
        $this->assertDatabaseHas('v2_deliveries', ['id' => $row->id, 'reason' => 'transport_failed']);
    }

    private function enableSigned(): void
    {
        $this->signed = true;
        $acl = base_path('docs/deployment/phase-e/mosquitto.acl.example');
        config(['integration_v2.simulation' => false, 'integration_live.v2_enabled' => true, 'integration_live.v21_enabled' => true,
            'integration_live.acceptance' => 'phase_e_isolated_staging', 'integration_live.username' => 'poultry-backend',
            'integration_live.password' => 'dummy-only-test', 'integration_live.acl_file' => $acl, 'integration_live.acl_sha256' => hash_file('sha256', $acl),
            'integration_live.devices' => ['ESP32_DEVICE_A' => ['coop_id' => 1, 'type' => 'esp32', 'key' => str_repeat('a', 64)],
                'ESP32_DEVICE_B' => ['coop_id' => 1, 'type' => 'nodemcu_esp8266', 'key' => str_repeat('b', 64)]]]);
        $factory = Mockery::mock(Factory::class)->makePartial();
        $client = Mockery::mock(StagingMqttClient::class);
        $client->shouldReceive('connect');
        $client->shouldReceive('publish')->andReturnUsing(function ($topic, $frame, $qos, $retained) {
            $this->sent[] = compact('topic', 'frame', 'qos', 'retained');
        });
        $client->shouldReceive('loop');
        $client->shouldReceive('brokerAcknowledged')->andReturn(true);
        $client->shouldReceive('isConnected')->andReturn(true);
        $client->shouldReceive('disconnect');
        $factory->shouldReceive('publisher')->andReturn($client);
        $this->app->instance(Factory::class, $factory);
    }

    private function signedReceive(array $w, string $suffix, bool $retained = false, string $direction = 'up'): string
    {
        $topic = "smart-kandang/coops/{$this->coop->id}/devices/{$this->device->device_identifier}/integration/v2/$suffix";
        $frame = Envelope::frame($topic, CanonicalPayload::encode($w), $direction, str_repeat('a', 64));

        return app(Receiver::class)->receive(str_replace('/v2/', '/v2/signed/', $topic), $frame, $retained);
    }

    public function test_existing_signed_transport_carries_local_protocol_and_rejects_mac_topic_direction_retain_gpio(): void
    {
        $this->enableSigned();
        $this->ready();
        $row = $this->manual();
        $last = end($this->sent);
        $logical = Boundary::topic($this->device, 'lighting-mode');
        $this->assertSame(str_replace('/v2/', '/v2/signed/', $logical), $last['topic']);
        $this->assertSame(1, $last['qos']);
        $this->assertFalse($last['retained']);
        $this->assertSame(Envelope::mac($logical, substr($last['frame'], 65), 'down', str_repeat('a', 64)), substr($last['frame'], 0, 64));
        $this->travel(1)->seconds();
        $command = app(Control::class)->command($this->device, $this->admin, (string) Str::uuid(), 2, false, 30);
        $this->assertSame('published', app(Dispatcher::class)->dispatch($command->id));
        $this->receive($this->ackWire($command));
        $expires = json_decode($row->payload, true)['expires_at'];
        $report = $this->reportWire(['mode' => 'manual', 'authority' => 'remote_manual', 'last_request_id' => $command->message_id,
            'override_expires_at' => $expires, 'expires_at' => $expires]);
        $this->reject(fn () => $this->receive(array_replace($report, ['gpio_state' => false])));
        $this->assertSame('accepted', $this->receive($report));
        $this->assertSame('manual', app(Projection::class)->snapshot($this->device)['applied_mode']);
        $this->assertNull(app(Projection::class)->snapshot($this->device)['gpio_reported']);
        $w = $this->ackWire($row);
        $this->reject(fn () => $this->signedReceive($w, 'actuator/ack', false, 'down'));
        $this->reject(fn () => $this->signedReceive($w, 'actuator/status'));
        $this->reject(fn () => $this->signedReceive($w, 'actuator/ack', true));
        $this->reject(fn () => $this->signedReceive(array_replace($w, ['device_identifier' => 'ESP32_DEVICE_B']), 'actuator/ack'));
        $this->reject(fn () => $this->signedReceive(array_replace($w, ['status' => 'applied', 'gpio_state' => true]), 'actuator/ack'));
        $raw = CanonicalPayload::encode($w);
        $topic = Boundary::topic($this->device, 'lighting-ack');
        $frame = Envelope::frame($topic, $raw, 'up', str_repeat('a', 64));
        $wireTopic = str_replace('/v2/', '/v2/signed/', $topic);
        $this->reject(fn () => app(Receiver::class)->receive($wireTopic, str_replace('accepted', 'rejected', $frame), false));
        $raw = '{"mode":"auto",'.substr($raw, 1);
        $this->reject(fn () => app(Receiver::class)->receive($wireTopic, Envelope::frame($topic, $raw, 'up', str_repeat('a', 64)), false));
        $this->assertFalse(Policy::physical($this->device));
        config(['integration_live.host' => '192.0.2.1']);
        $this->assertFalse(Policy::approved($this->device));
        $this->reject(fn () => $this->signedReceive($w, 'actuator/ack'));
    }
}
