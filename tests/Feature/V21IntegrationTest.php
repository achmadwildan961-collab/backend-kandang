<?php

namespace Tests\Feature;

use App\Services\Firmware\StagingIdentity;
use App\Services\Firmware\V21\Contract;
use App\Services\Integration\CanonicalPayload;
use App\Services\Integration\V2\Boundary;
use App\Services\Integration\V2\Dispatcher;
use App\Services\Integration\V2\Lighting;
use App\Services\Integration\V2\Monitor;
use App\Services\Integration\V21\Ingress;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\V2TestCase;

class V21IntegrationTest extends V2TestCase
{
    private function hello(int $sequence = 1, array $changes = []): array
    {
        return array_replace(['schema_version' => 2, 'contract' => 'phase8_4_demo_v2_1', 'kind' => 'session_hello',
            'coop_id' => $this->coop->id, 'device_identifier' => $this->device->device_identifier,
            'message_id' => (string) Str::uuid(), 'boot_id' => $this->boot, 'sequence' => $sequence,
            'sent_at' => Boundary::stamp(), 'expires_at' => now()->addSeconds(30)->format('Y-m-d\TH:i:s\Z')], $changes);
    }

    private function ingest(array $wire, bool $retained = false, $device = null): array
    {
        $device ??= $this->device;

        return app(Ingress::class)->ingest($device, Ingress::topic($device, $wire['kind'] === 'session_hello' ? 'session-hello' : 'actuator-ack'), $wire, $retained);
    }

    private function command(): object
    {
        $this->ingest($this->hello());
        $row = $this->stage(['lighting_mode' => 'manual']);
        $this->assertSame('published', app(Dispatcher::class)->dispatch($row->id));
        $this->feedback($this->wire('ack', 2));
        $command = app(Lighting::class)->manual($this->device, $this->admin, (string) Str::uuid(), 1, true, 30);
        $this->assertSame('published', app(Dispatcher::class)->dispatch($command->id));

        return $command;
    }

    private function ack(object $command, int $sequence = 3, array $changes = []): array
    {
        return array_replace($this->hello($sequence), ['kind' => 'command_ack', 'config_version' => $command->config_version,
            'request_id' => $command->message_id, 'actuator' => 'light', 'status' => 'accepted', 'reason' => null, 'gpio_state' => null], $changes);
    }

    public function test_separate_lock_fixtures_mapping_and_legacy_artifacts_are_intact(): void
    {
        $root = base_path('contracts/firmware/v2_1');
        $lock = json_decode(file_get_contents("$root/contract-lock.json"), true);
        foreach ($lock['schemas'] as $name => $hash) {
            $this->assertSame($hash, hash_file('sha256', "$root/schemas/$name"));
        }
        foreach ($lock['fixtures'] as $fixture) {
            $this->assertSame($fixture['sha256'], hash_file('sha256', $root.'/'.$fixture['file']));
            app(Contract::class)->validate($fixture['schema'], json_decode(file_get_contents($root.'/'.$fixture['file']), true));
        }
        $pins = array_map(fn ($a) => $a['gpio_target'], app(Monitor::class)->device($this->device)['actuators']);
        $this->assertSame(['heater' => 25, 'light' => 32, 'cooling_fan' => 26, 'exhaust_fan' => 27], $pins);
        $this->assertFalse(Boundary::canPublish() && ! app()->runningUnitTests());
    }

    public function test_hello_ready_commit_rollback_duplicate_and_no_heartbeat_claim(): void
    {
        $seen = $this->device->last_seen_at;
        DB::beginTransaction();
        $this->ingest($this->hello());
        $this->assertSame([], $this->transport->messages);
        DB::rollBack();
        $this->assertDatabaseCount('v21_session_replies', 0);
        $wire = $this->hello();
        $result = $this->ingest($wire);
        $this->assertSame('accepted', $result['result']);
        $this->assertFalse($this->transport->messages[0]['retained']);
        $this->assertSame($wire['message_id'], $result['ready']['hello_message_id']);
        $expires = DB::table('v2_sessions')->where('current', true)->value('enrolled_until');
        $this->travel(1)->seconds();
        $this->assertSame('duplicate', $this->ingest($wire)['result']);
        $this->assertSame($expires, DB::table('v2_sessions')->where('current', true)->value('enrolled_until'));
        $this->assertSame($this->transport->messages[0]['payload'], $this->transport->messages[1]['payload']);
        $this->assertTrue($seen->eq($this->device->fresh()->last_seen_at));
        $this->assertFalse(app(Monitor::class)->device($this->device)['online']);
    }

    public function test_scope_retained_future_expired_hello_collision_and_sequence_replay(): void
    {
        $wire = $this->hello();
        $this->reject(fn () => $this->ingest($wire, true));
        $this->reject(fn () => $this->ingest(array_replace($wire, ['coop_id' => $this->otherCoop->id])));
        $this->reject(fn () => $this->ingest(array_replace($wire, ['sent_at' => now()->addSecond()->format('Y-m-d\TH:i:s\Z')])));
        $this->ingest($wire);
        $this->reject(fn () => $this->ingest(array_replace($wire, ['sequence' => 2])));
        $this->reject(fn () => $this->ingest($this->hello(1)));
        $this->travel(30)->seconds();
        $this->reject(fn () => $this->ingest($wire));
        $this->assertDatabaseCount('v21_session_replies', 1);
    }

    public function test_new_boot_retires_old_commands_reports_and_reenrolls_outdoor(): void
    {
        $command = $this->command();
        $old = $this->boot;
        $this->travel(1)->seconds();
        $this->boot = (string) Str::uuid();
        $this->ingest($this->hello());
        $this->assertDatabaseHas('v2_deliveries', ['id' => $command->id, 'status' => 'failed', 'reason' => 'boot_changed']);
        $this->reject(fn () => $this->ingest($this->hello(5, ['boot_id' => $old])));
        $outside = $this->hello(1, ['device_identifier' => $this->outdoor->device_identifier, 'boot_id' => (string) Str::uuid()]);
        $this->assertSame('accepted', $this->ingest($outside, device: $this->outdoor)['result']);
        $this->assertDatabaseHas('v2_sessions', ['device_id' => $this->outdoor->id, 'protocol' => 'v2.1', 'last_feedback_at' => null]);
    }

    public function test_command_ack_is_separate_idempotent_not_gpio_and_disabled_driver_rejects_applied(): void
    {
        $command = $this->command();
        $wire = $this->ack($command);
        $this->assertSame('accepted', $this->ingest($wire)['result']);
        $this->assertSame('duplicate', $this->ingest($wire)['result']);
        $state = app(Monitor::class)->device($this->device)['actuators']['light'];
        $this->assertTrue($state['requested']);
        $this->assertTrue($state['acknowledged']);
        $this->assertSame('accepted', $state['acknowledgement_status']);
        $this->assertNull($state['gpio_reported']);
        $this->assertDatabaseCount('v2_reports', 0);
        $this->reject(fn () => $this->ingest($this->ack($command, 4, ['status' => 'applied', 'gpio_state' => true])));
        $this->ingest($this->ack($command, 4, ['status' => 'rejected', 'reason' => 'physical_outputs_disabled']));
        $state = app(Monitor::class)->device($this->device)['actuators']['light'];
        $this->assertNull($state['acknowledged']);
        $this->assertSame('rejected', $state['acknowledgement_status']);
        $this->assertNull($state['gpio_reported']);
        $this->reject(fn () => $this->ingest($this->ack($command, 5)));
        $this->reject(fn () => $this->feedback($this->wire('report', 4)));
        $this->feedback($this->wire('report', 5)); // Shared monotonic board sequence.
    }

    public function test_ack_must_match_active_nonretained_unexpired_boot_and_version(): void
    {
        $command = $this->command();
        foreach (['request_id' => (string) Str::uuid(), 'boot_id' => (string) Str::uuid(), 'config_version' => 2, 'actuator' => 'heater'] as $field => $value) {
            $this->reject(fn () => $this->ingest($this->ack($command, 3, [$field => $value])));
        }
        $this->reject(fn () => $this->ingest($this->ack($command), true));
        $this->travel(30)->seconds();
        $this->reject(fn () => $this->ingest($this->ack($command)));
        $this->assertDatabaseCount('v21_command_acks', 0);
    }

    public function test_expired_enrollment_cannot_publish_or_report_and_stale_ready_is_not_renewed(): void
    {
        $this->ingest($this->hello());
        $row = $this->stage();
        $this->travel(120)->seconds();
        $this->assertSame('session_expired', app(Dispatcher::class)->dispatch($row->id));
        $this->reject(fn () => $this->feedback($this->wire('report', 2)));
        $this->assertSame('expired_or_superseded', app(Ingress::class)->publishReady(1));
        $this->ingest($this->hello(2));
        $this->assertTrue(Boundary::time(DB::table('v2_sessions')->where('current', true)->value('enrolled_until'))->isFuture());
    }

    public function test_live_gate_stays_locked_and_unauthenticated_payload_cannot_enroll(): void
    {
        config(['integration_v2.simulation' => false]);
        $this->reject(fn () => $this->ingest($this->hello()));
        $this->assertSame('blocked', app(Ingress::class)->publishReady(1));
        $this->assertDatabaseCount('v21_session_replies', 0);
    }

    public function test_cpp_disabled_ack_validates_and_is_recorded_without_gpio_output(): void
    {
        $command = $this->command();
        $runner = getenv('POULTRIQ_NATIVE_V21_RUNNER') ?: base_path('.runtime/phase8-4-v21/native_v21_runner.exe');
        if (! is_file($runner)) {
            $this->markTestSkipped('V2.1 native runner unavailable.');
        }
        $config = DB::table('v2_configurations')->where('device_id', $this->device->id)->value('payload');
        $input = ['mode' => 'disabled-ack', 'config' => $config, 'raw' => $command->payload, 'coop' => $this->coop->id,
            'device' => $this->device->device_identifier, 'boot' => $this->boot, 'now' => now()->timestamp, 'sequence' => 3];
        $process = new Process([$runner], base_path(), input: json_encode($input)."\n", timeout: 30);
        $process->mustRun();
        $result = json_decode($process->getOutput(), true);
        $this->assertTrue($result['ok']);
        $this->assertSame('accepted', $this->ingest($result['payload'])['result']);
        $this->assertDatabaseHas('v21_command_acks', ['status' => 'rejected', 'reason' => 'physical_outputs_disabled', 'gpio_state' => null]);
        $this->assertDatabaseCount('v2_reports', 0);
    }

    public function test_trusted_staging_identity_enrolls_but_cannot_enable_live_ready_publisher(): void
    {
        $this->device->update(['device_identifier' => 'VIRTUAL_INDOOR']);
        config(['integration_v2.simulation' => false, 'firmware.staging.enabled' => true,
            'firmware.staging.virtual_only' => true, 'firmware.staging.integration_enabled' => true,
            'firmware.staging.host' => '127.0.0.1', 'firmware.staging.port' => 18884, 'firmware.staging.tls' => false,
            'firmware.staging.username' => 'virtual-backend', 'firmware.staging.password' => 'synthetic-test-only',
            'firmware.staging.scopes' => ['VIRTUAL_INDOOR' => $this->coop->id],
            'firmware.staging.device_password_hashes' => ['VIRTUAL_INDOOR' => password_hash('synthetic-device-only', PASSWORD_BCRYPT, ['cost' => 4])]]);
        $this->reject(fn () => StagingIdentity::authenticate('VIRTUAL_INDOOR', 'wrong'));
        $identity = StagingIdentity::authenticate('VIRTUAL_INDOOR', 'synthetic-device-only');
        $wire = $this->hello();
        $result = app(Ingress::class)->ingest($identity->device(), Ingress::topic($this->device, 'session-hello'), $wire, false, $identity);
        $this->assertSame('accepted', $result['result']);
        $this->assertDatabaseHas('v21_session_replies', ['status' => 'blocked']);
        $this->assertDatabaseHas('v2_sessions', ['protocol' => 'v2.1', 'enrolled_until' => null]);
        $this->assertSame([], $this->transport->messages);
        config(['firmware.staging.scopes' => ['VIRTUAL_INDOOR' => $this->otherCoop->id]]);
        $this->reject(fn () => app(Ingress::class)->ingest($this->device, Ingress::topic($this->device, 'session-hello'), $wire, false, $identity));
        config(['integration_v2.simulation' => true]);
        $this->assertSame('skipped', app(Ingress::class)->publishReady(1));
    }

    public function test_ready_retry_is_immutable_bounded_and_does_not_enroll_on_transport_failure(): void
    {
        $this->transport->failures = 3;
        $wire = $this->hello();
        $first = $this->ingest($wire);
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame(CanonicalPayload::encode($first['ready']), CanonicalPayload::encode($this->ingest($wire)['ready']));
        }
        $this->assertDatabaseHas('v21_session_replies', ['attempts' => 3, 'status' => 'pending']);
        $this->assertDatabaseHas('v2_sessions', ['protocol' => 'v2.1', 'enrolled_until' => null]);
        $this->assertSame([], $this->transport->messages);
        $this->travel(1)->seconds();
        $this->ingest($this->hello(2));
        $this->assertCount(1, $this->transport->messages);
    }

    public function test_old_light_ack_cannot_acknowledge_new_request_or_move_time_backwards(): void
    {
        $first = $this->command();
        $this->travel(1)->seconds();
        $second = app(Lighting::class)->manual($this->device, $this->admin, (string) Str::uuid(), 1, false, 20);
        app(Dispatcher::class)->dispatch($second->id);
        $this->reject(fn () => $this->ingest($this->ack($first, 3, ['expires_at' => Boundary::time($first->expires_at)->format('Y-m-d\TH:i:s\Z')])));
        $ack = $this->ack($second, 3, ['expires_at' => Boundary::time($second->expires_at)->format('Y-m-d\TH:i:s\Z')]);
        $this->ingest($ack);
        $this->assertFalse(app(Monitor::class)->device($this->device)['actuators']['light']['acknowledged']);
        $this->travel(1)->seconds();
        $this->ingest($this->hello(4));
        $this->reject(fn () => $this->ingest(array_replace($ack, ['message_id' => (string) Str::uuid(), 'sequence' => 5])));
    }
}
