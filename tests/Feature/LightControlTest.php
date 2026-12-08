<?php

namespace Tests\Feature;

use App\Services\Integration\V2\Boundary;
use App\Services\Integration\V2\Configuration;
use App\Services\Integration\V2\Dispatcher;
use App\Services\Integration\V21\Ingress;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\V2TestCase;

class LightControlTest extends V2TestCase
{
    private function ready(): void
    {
        $wire = ['schema_version' => 2, 'contract' => 'phase8_4_demo_v2_1', 'kind' => 'session_hello',
            'coop_id' => $this->coop->id, 'device_identifier' => $this->device->device_identifier, 'message_id' => (string) Str::uuid(),
            'boot_id' => $this->boot, 'sequence' => 1, 'sent_at' => Boundary::stamp(), 'expires_at' => now()->addSeconds(30)->format('Y-m-d\TH:i:s\Z')];
        app(Ingress::class)->ingest($this->device, Ingress::topic($this->device, 'session-hello'), $wire);
        $row = $this->stage(['lighting_mode' => 'manual']);
        app(Dispatcher::class)->dispatch($row->id);
        $this->feedback($this->wire('ack', 2));
    }

    private function command(bool $desired, ?string $id = null): array
    {
        return ['device_identifier' => $this->device->device_identifier, 'request_id' => $id ?? (string) Str::uuid(),
            'config_version' => 1, 'desired_state' => $desired, 'ttl_seconds' => 30];
    }

    public function test_admin_on_off_duplicate_and_expiry_never_fabricate_gpio(): void
    {
        $this->ready();
        $this->assertEquals(json_decode(file_get_contents(base_path('contracts/http/lighting-control-v1.json')), true),
            $this->asUser($this->admin)->getJson($this->uri('light'))->assertOk()->json('data'));
        $this->asUser($this->admin)->getJson($this->uri('light'))->assertOk()
            ->assertJsonPath('data.capabilities.manual_commands', true)->assertJsonPath('data.capabilities.manual_physical_control', false);
        foreach ([true, false] as $desired) {
            $this->travel(1)->seconds();
            $payload = $this->command($desired);
            $response = $this->postJson($this->uri('light/commands'), $payload)->assertStatus(202);
            $id = $response->json('data.id');
            $this->postJson($this->uri('light/commands'), $payload)->assertStatus(202)->assertJsonPath('data.id', $id);
            $this->getJson($this->uri('light'))->assertOk()->assertJsonPath('data.command.requested', $desired)
                ->assertJsonPath('data.command.status', 'queued')->assertJsonPath('data.gpio_reported', null);
            app(Dispatcher::class)->dispatch($id);
            $this->getJson($this->uri('light'))->assertOk()->assertJsonPath('data.command.status', 'published')
                ->assertJsonPath('data.command.acknowledged', null);
        }
        $this->travel(31)->seconds();
        $this->getJson($this->uri('light'))->assertOk()->assertJsonPath('data.command.status', 'expired')->assertJsonPath('data.gpio_reported', null);
        $this->postJson($this->uri('light/commands'), $payload)->assertStatus(202)->assertJsonPath('data.expired', true);
    }

    public function test_mode_cas_preserves_every_other_setting_and_needs_new_ack(): void
    {
        $this->ready();
        $before = app(Configuration::class)->current($this->device);
        $payload = ['device_identifier' => $this->device->device_identifier, 'lighting_mode' => 'auto', 'expected_config_version' => 1];
        $this->asUser($this->admin)->putJson($this->uri('light/mode'), $payload)->assertStatus(202)
            ->assertJsonPath('data.requested_mode', 'auto')->assertJsonPath('data.applied_mode', null);
        $after = app(Configuration::class)->current($this->device);
        $this->assertSame(array_replace($before['settings'], ['lighting_mode' => 'auto']), $after['settings']);
        $this->assertSame($before['expires_at'], $after['expires_at']);
        $this->putJson($this->uri('light/mode'), $payload)->assertStatus(409);
        $row = DB::table('v2_deliveries')->where('kind', 'config')->latest('id')->first();
        app(Dispatcher::class)->dispatch($row->id);
        $this->feedback($this->wire('ack', 3));
        $this->getJson($this->uri('light'))->assertOk()->assertJsonPath('data.applied_mode', 'auto')->assertJsonPath('data.capabilities.manual_commands', false);
        $this->putJson($this->uri('light/mode'), array_replace($payload, ['expected_config_version' => 2, 'lighting_mode' => 'manual']))->assertStatus(202)
            ->assertJsonPath('data.requested_mode', 'manual')->assertJsonPath('data.capabilities.manual_commands', false);
    }

    public function test_authorization_scope_validation_offline_and_default_gate(): void
    {
        $this->ready();
        $mode = ['device_identifier' => $this->device->device_identifier, 'lighting_mode' => 'auto', 'expected_config_version' => 1];
        $this->asUser($this->user)->putJson($this->uri('light/mode'), $mode)->assertForbidden();
        $this->postJson($this->uri('light/commands'), $this->command(true))->assertForbidden();
        $this->asUser($this->outsider)->getJson($this->uri('light'))->assertForbidden();
        $this->asUser($this->admin)->putJson($this->uri('light/mode'), array_replace($mode, ['device_identifier' => $this->outdoor->device_identifier]))->assertNotFound();
        $this->putJson(str_replace('/coops/'.$this->coop->id.'/', '/coops/'.$this->otherCoop->id.'/', $this->uri('light/mode')), $mode)->assertNotFound();
        $this->putJson($this->uri('light/mode'), $mode + ['heater' => true])->assertStatus(422);
        $this->postJson($this->uri('light/commands'), array_replace($this->command(true), ['config_version' => 99]))->assertStatus(422);
        $this->device->update(['connection_status' => 'offline']);
        $this->getJson($this->uri('light'))->assertOk()->assertJsonPath('data.online', false)->assertJsonPath('data.capabilities.mode_selection', false);
        $this->putJson($this->uri('light/mode'), $mode)->assertStatus(409);
        config(['integration_v2.simulation' => false]);
        $this->postJson($this->uri('light/commands'), $this->command(true))->assertStatus(409);
        $this->getJson($this->uri('light'))->assertOk()->assertJsonPath('data.capabilities.manual_physical_control', false)
            ->assertJsonPath('data.unavailable_reason', 'physical_contract_unapproved');
    }

    public function test_command_ack_is_visible_without_becoming_gpio_or_config_ack(): void
    {
        $this->ready();
        $payload = $this->command(true);
        $id = $this->asUser($this->admin)->postJson($this->uri('light/commands'), $payload)->assertStatus(202)->json('data.id');
        app(Dispatcher::class)->dispatch($id);
        $ack = ['schema_version' => 2, 'contract' => 'phase8_4_demo_v2_1', 'kind' => 'command_ack', 'coop_id' => $this->coop->id,
            'device_identifier' => $this->device->device_identifier, 'message_id' => (string) Str::uuid(), 'boot_id' => $this->boot,
            'sequence' => 3, 'sent_at' => Boundary::stamp(), 'expires_at' => now()->addSeconds(30)->format('Y-m-d\TH:i:s\Z'),
            'config_version' => 1, 'request_id' => $payload['request_id'], 'actuator' => 'light', 'status' => 'accepted', 'reason' => null, 'gpio_state' => null];
        app(Ingress::class)->ingest($this->device, Ingress::topic($this->device, 'actuator-ack'), $ack);
        $this->getJson($this->uri('light'))->assertOk()->assertJsonPath('data.command.status', 'acknowledged')
            ->assertJsonPath('data.command.acknowledged', true)->assertJsonPath('data.gpio_reported', null)->assertJsonPath('data.physical_verified', false);
        $ack = array_replace($ack, ['message_id' => (string) Str::uuid(), 'sequence' => 4, 'status' => 'rejected', 'reason' => 'physical_outputs_disabled']);
        app(Ingress::class)->ingest($this->device, Ingress::topic($this->device, 'actuator-ack'), $ack);
        $this->getJson($this->uri('light'))->assertOk()->assertJsonPath('data.command.status', 'rejected')->assertJsonPath('data.command.acknowledged', null);
    }
}
