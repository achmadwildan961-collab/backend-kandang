<?php

namespace Tests\Feature;

use App\Services\Firmware\StagingMqttClient;
use App\Services\Integration\CanonicalPayload;
use App\Services\Integration\Live\Acl;
use App\Services\Integration\Live\Envelope;
use App\Services\Integration\Live\Factory;
use App\Services\Integration\Live\Identity;
use App\Services\Integration\Live\Preflight;
use App\Services\Integration\Live\Profile;
use App\Services\Integration\Live\ReadyDelivery;
use App\Services\Integration\Live\Receiver;
use App\Services\Integration\Live\Sweep;
use App\Services\Integration\Live\Transport;
use App\Services\Integration\Live\Worker;
use App\Services\Integration\V2\Boundary;
use App\Services\Integration\V2\Dispatcher;
use App\Services\Integration\V2\Display;
use App\Services\Integration\V2\Lighting;
use App\Services\Integration\V2\Monitor;
use App\Services\Mqtt\CommitAwareMqttClient;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Message;
use PhpMqtt\Client\MessageType;
use Symfony\Component\Process\Process;
use Tests\V2TestCase;

class LiveIntegrationTest extends V2TestCase
{
    private array $sent = [];

    private int $failures = 0;

    private bool $brokerAck = true;

    private $onConnect = null;

    private function enable(): void
    {
        $acl = base_path('docs/deployment/phase-e/mosquitto.acl.example');
        config(['integration_v2.simulation' => false, 'integration_live.v2_enabled' => true,
            'integration_live.host' => '127.0.0.1', 'integration_live.port' => 18885, 'integration_live.physical_outputs' => false,
            'integration_live.v21_enabled' => true, 'integration_live.acceptance' => 'phase_e_isolated_staging',
            'integration_live.username' => 'poultry-backend', 'integration_live.password' => 'dummy-only-test',
            'integration_live.acl_file' => $acl, 'integration_live.acl_sha256' => hash_file('sha256', $acl),
            'integration_live.devices' => ['ESP32_DEVICE_A' => ['coop_id' => 1, 'type' => 'esp32', 'key' => str_repeat('a', 64)],
                'ESP32_DEVICE_B' => ['coop_id' => 1, 'type' => 'nodemcu_esp8266', 'key' => str_repeat('b', 64)]]]);
        $factory = Mockery::mock(Factory::class)->makePartial();
        $factory->shouldReceive('publisher')->andReturnUsing(function () {
            $client = Mockery::mock(StagingMqttClient::class);
            $client->shouldReceive('connect')->once()->andReturnUsing(function () {
                if ($this->onConnect) {
                    ($this->onConnect)();
                }
                if ($this->failures > 0) {
                    $this->failures--;
                    throw new \RuntimeException('dummy-only-test');
                }
            });
            $client->shouldReceive('publish')->andReturnUsing(function ($topic, $frame, $qos, $retained) {
                $this->sent[] = compact('topic', 'frame', 'qos', 'retained');
            });
            $client->shouldReceive('loop');
            $client->shouldReceive('brokerAcknowledged')->andReturnUsing(fn () => $this->brokerAck);
            $client->shouldReceive('isConnected')->andReturn(true);
            $client->shouldReceive('disconnect');

            return $client;
        });
        $this->app->instance(Factory::class, $factory);
        $this->app->forgetInstance(Transport::class);
    }

    public function test_runtime_profile_api_and_worker_share_digest_and_restore_request_config(): void
    {
        $defaults = config('integration_live');
        $this->enable();
        $settings = config('integration_live');
        config(['integration_live' => $defaults]);
        $file = tempnam(sys_get_temp_dir(), 'poultriq-profile-');
        file_put_contents($file, json_encode($settings));
        chmod($file, 0600);
        putenv('POULTRIQ_STAGING_PROFILE='.$file);
        putenv('POULTRIQ_STAGING_PROFILE_SHA256='.hash_file('sha256', $file));
        try {
            $this->asUser($this->admin)->getJson($this->uri('configuration'))
                ->assertOk()->assertJsonPath('data.signed_staging_delivery_enabled', true)
                ->assertJsonPath('data.physical_commands_enabled', false);
            $this->assertSame($defaults, config('integration_live'));
            $input = ['device_identifier' => 'ESP32_DEVICE_A', 'expected_config_version' => 0,
                'ttl_seconds' => 3600, 'settings' => $this->settingsV2()];
            $this->putJson($this->uri('configuration'), $input)->assertOk();
            $this->assertDatabaseHas('v2_deliveries', ['transport_channel' => 'signed_staging', 'status' => 'pending']);
            $this->assertSame([], $this->sent);
            $this->assertSame($defaults, config('integration_live'));
            $this->putJson($this->uri('configuration'), $input)->assertStatus(409);
            $this->asUser($this->user)->putJson($this->uri('configuration'), $input)->assertForbidden();
            $this->asUser($this->outsider)->getJson($this->uri('configuration'))->assertForbidden();
            $this->assertSame($defaults, config('integration_live'));
            $this->asUser($this->admin)->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])
                ->withHeader('X-Forwarded-For', '127.0.0.1')->getJson($this->uri('configuration'))->assertStatus(503);
            $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
            $this->artisan('integration:v21-staging', ['--preflight' => true])->assertExitCode(0);
            $this->assertSame($settings, config('integration_live'));
            config(['integration_live' => $defaults]);
            file_put_contents($file, json_encode(array_replace($settings, ['client_id' => 'changed'])));
            $this->getJson($this->uri('configuration'))->assertStatus(503);
            $this->artisan('integration:v21-staging', ['--preflight' => true])->assertExitCode(1);
            $this->assertSame($defaults, config('integration_live'));
            $this->assertSame([], $this->sent);
        } finally {
            putenv('POULTRIQ_STAGING_PROFILE');
            putenv('POULTRIQ_STAGING_PROFILE_SHA256');
            unlink($file);
        }
    }

    public function test_invalid_profile_is_atomic_and_incomplete_runtime_profile_fails_closed(): void
    {
        $defaults = config('integration_live');
        $file = tempnam(sys_get_temp_dir(), 'poultriq-profile-');
        file_put_contents($file, json_encode(['v2_enabled' => true, 'physical_outputs' => true]));
        chmod($file, 0600);
        try {
            $this->reject(fn () => Profile::load($file));
            $this->assertSame($defaults, config('integration_live'));
            putenv('POULTRIQ_STAGING_PROFILE='.$file);
            $this->reject(fn () => Profile::loadRuntime());
            $this->assertSame($defaults, config('integration_live'));
            $this->enable();
            $incomplete = config('integration_live');
            unset($incomplete['client_id']); // Otherwise valid; must not inherit a process-specific value.
            config(['integration_live' => $defaults]);
            file_put_contents($file, json_encode($incomplete));
            putenv('POULTRIQ_STAGING_PROFILE_SHA256='.hash_file('sha256', $file));
            $this->reject(fn () => Profile::loadRuntime());
            $this->assertSame($defaults, config('integration_live'));
            putenv('POULTRIQ_STAGING_PROFILE='.base_path('composer.json'));
            putenv('POULTRIQ_STAGING_PROFILE_SHA256='.hash_file('sha256', base_path('composer.json')));
            $this->reject(fn () => Profile::loadRuntime());
        } finally {
            putenv('POULTRIQ_STAGING_PROFILE');
            putenv('POULTRIQ_STAGING_PROFILE_SHA256');
            unlink($file);
        }
    }

    private function hello(int $sequence = 1, string $device = 'ESP32_DEVICE_A'): array
    {
        return ['schema_version' => 2, 'contract' => 'phase8_4_demo_v2_1', 'kind' => 'session_hello',
            'coop_id' => 1, 'device_identifier' => $device, 'boot_id' => $this->boot,
            'message_id' => (string) Str::uuid(), 'sequence' => $sequence, 'sent_at' => Boundary::stamp(),
            'expires_at' => now()->addSeconds(30)->format('Y-m-d\TH:i:s\Z')];
    }

    private function signed(array $wire, ?string $suffix = null): array
    {
        $suffix ??= ['session_hello' => 'session/hello', 'ack' => 'ack', 'report' => 'actuator/status', 'command_ack' => 'actuator/ack'][$wire['kind']];
        $topic = 'smart-kandang/coops/1/devices/'.$wire['device_identifier'].'/integration/v2/'.$suffix;
        $key = config('integration_live.devices')[$wire['device_identifier']]['key'];

        return [str_replace('/v2/', '/v2/signed/', $topic), Envelope::frame($topic, CanonicalPayload::encode($wire), 'up', $key)];
    }

    private function receive(array $wire): string
    {
        [$topic, $frame] = $this->signed($wire);

        return app(Receiver::class)->receive($topic, $frame, false);
    }

    private function enrollAndConfigure(): object
    {
        $this->enable();
        $this->assertSame('accepted', $this->receive($this->hello()));
        $row = $this->stage(['lighting_mode' => 'manual']);
        $this->assertSame('published', app(Dispatcher::class)->dispatch($row->id));
        $this->assertSame('accepted', $this->receive($this->wire('ack', 2)));

        return $row;
    }

    public function test_default_and_every_preflight_gate_fail_closed_without_broker(): void
    {
        $this->assertFalse(Preflight::enabled());
        foreach (['v2_enabled' => false, 'v21_enabled' => false, 'acceptance' => 'yes', 'host' => '192.168.18.66',
            'port' => 1883, 'physical_outputs' => true, 'password' => null, 'acl_sha256' => str_repeat('0', 64), 'devices' => []] as $key => $value) {
            $this->enable();
            config(["integration_live.$key" => $value]);
            $this->assertFalse(Preflight::enabled(), $key);
            $this->reject(fn () => app(Factory::class)->settings());
        }
        $this->assertSame([], $this->sent);
        $this->enable();
        $this->assertFalse(Boundary::canPublish());
        $this->assertTrue(Preflight::enabled());
        $this->app['env'] = 'production';
        $this->assertFalse(Preflight::enabled());
    }

    public function test_mac_identity_scope_direction_role_revocation_and_unsigned_rejection(): void
    {
        $this->enable();
        $wire = $this->hello();
        [$topic, $frame] = $this->signed($wire);
        foreach ([[$topic, substr_replace($frame, '0', 0, 1), false], [str_replace('DEVICE_A', 'DEVICE_B', $topic), $frame, false],
            [$topic, $frame, true], [str_replace('/signed/', '/', $topic), $frame, false], [$topic, str_repeat('x', 2049), false]] as $args) {
            $this->reject(fn () => app(Receiver::class)->receive(...$args));
        }
        $logical = str_replace('/signed/', '/', $topic);
        $this->reject(fn () => app(Receiver::class)->receive($topic, Envelope::frame($logical, CanonicalPayload::encode($wire), 'down', str_repeat('a', 64)), false));
        [$identity] = Identity::verify($topic, $frame, false);
        config(['integration_live.devices.ESP32_DEVICE_A.key' => str_repeat('c', 64)]);
        $this->reject(fn () => $identity->authorize($this->device));
        $this->reject(fn () => app(Receiver::class)->receive($topic, $frame, false));
        $this->assertDatabaseCount('v21_session_replies', 0);
    }

    public function test_outer_commit_rollback_immutable_ready_retry_and_no_heartbeat(): void
    {
        $this->enable();
        DB::beginTransaction();
        $this->receive($this->hello());
        $this->assertSame([], $this->sent);
        DB::rollBack();
        $this->assertDatabaseCount('v21_session_replies', 0);
        $this->failures = 1;
        $wire = $this->hello();
        $this->receive($wire);
        $this->assertDatabaseHas('v21_session_replies', ['status' => 'pending', 'attempts' => 1, 'reason' => 'transport_retry']);
        $this->assertDatabaseHas('v2_sessions', ['enrolled_until' => null]);
        $this->travel(5)->seconds();
        app(Sweep::class)->run();
        $this->assertCount(1, $this->sent);
        $first = $this->sent[0];
        $this->assertSame('duplicate', $this->receive($wire));
        $this->assertSame($first, $this->sent[1]);
        $this->assertSame(1, $first['qos']);
        $this->assertFalse($first['retained']);
        $this->assertFalse(app(Monitor::class)->device($this->device)['online']);
    }

    public function test_config_report_light_ack_and_display_preserve_physical_unknown(): void
    {
        $this->enrollAndConfigure();
        $this->assertTrue($this->sent[1]['retained']);
        $this->assertSame('accepted', $this->receive($this->wire('report', 3)));
        $this->reject(fn () => $this->receive($this->wire('report', 4, ['states' => ['heater' => false, 'light' => true, 'cooling_fan' => false, 'exhaust_fan' => false]])));
        $command = app(Lighting::class)->manual($this->device, $this->admin, (string) Str::uuid(), 1, true, 30);
        $this->assertSame('published', app(Dispatcher::class)->dispatch($command->id));
        $ack = array_replace($this->hello(4), ['kind' => 'command_ack', 'config_version' => 1, 'request_id' => $command->message_id,
            'actuator' => 'light', 'status' => 'rejected', 'reason' => 'physical_outputs_disabled', 'gpio_state' => null]);
        $this->assertSame('accepted', $this->receive($ack));
        $state = app(Monitor::class)->device($this->device)['actuators']['light'];
        $this->assertTrue($state['requested']);
        $this->assertNull($state['acknowledged']);
        $this->assertSame('rejected', $state['acknowledgement_status']);
        $this->assertNull($state['gpio_reported']);
        $this->assertFalse($state['physical_verified']);
        $this->receive($this->hello(1, 'ESP32_DEVICE_B'));
        $id = app(Display::class)->stage($this->outdoor);
        $this->assertSame('published', app(Dispatcher::class)->dispatch($id));
        $this->assertStringEndsWith('/signed/display', end($this->sent)['topic']);
    }

    public function test_replay_expiry_new_boot_and_session_expiration(): void
    {
        $this->enrollAndConfigure();
        $this->reject(fn () => $this->receive($this->wire('report', 2)));
        $command = app(Lighting::class)->manual($this->device, $this->admin, (string) Str::uuid(), 1, true, 10);
        $this->travel(1)->seconds();
        $old = $this->boot;
        $this->boot = (string) Str::uuid();
        $this->receive($this->hello());
        $this->assertDatabaseHas('v2_deliveries', ['id' => $command->id, 'status' => 'failed', 'reason' => 'boot_changed']);
        $this->assertSame('skipped', app(Dispatcher::class)->dispatch($command->id));
        $this->reject(fn () => $this->receive(array_replace($this->hello(10), ['boot_id' => $old])));
        $this->travel(120)->seconds();
        $this->assertSame('session_expired', app(Dispatcher::class)->dispatch(1));
        $this->reject(fn () => $this->receive($this->wire('report', 3)));
    }

    public function test_does_not_drain_blocked_or_simulation_rows_or_publish_before_commit(): void
    {
        $fake = $this->stage();
        config(['integration_v2.simulation' => false]);
        $blocked = $this->stage(expected: 1);
        $this->enable();
        $this->receive($this->hello());
        $this->assertSame('skipped', app(Dispatcher::class)->dispatch($fake->id));
        $this->assertSame('skipped', app(Dispatcher::class)->dispatch($blocked->id));
        $row = $this->stage(expected: 2);
        DB::beginTransaction();
        $this->assertSame('uncommitted', app(Dispatcher::class)->dispatch($row->id));
        DB::rollBack();
        $this->assertCount(1, $this->sent);
    }

    public function test_connect_expiry_revocation_and_puback_timeout_are_not_applied(): void
    {
        $this->enable();
        $this->receive($this->hello());
        $row = $this->stage(ttl: 10);
        $this->onConnect = fn () => $this->travel(10)->seconds();
        $this->assertSame('retry', app(Dispatcher::class)->dispatch($row->id));
        $this->assertCount(1, $this->sent);
        $this->assertSame('expired', app(Dispatcher::class)->dispatch($row->id));
        $this->onConnect = null;
        $row = $this->stage(expected: 1);
        $this->brokerAck = false;
        $this->assertSame('retry', app(Dispatcher::class)->dispatch($row->id));
        $this->assertDatabaseHas('v2_deliveries', ['id' => $row->id, 'status' => 'pending', 'applied_at' => null]);
        $this->travel(5)->seconds();
        $this->brokerAck = true;
        $this->onConnect = fn () => config(['integration_live.devices.ESP32_DEVICE_A' => null]);
        $this->assertSame('retry', app(Dispatcher::class)->dispatch($row->id));
    }

    public function test_ready_expiry_exhaustion_and_crashed_worker_lease_recovery(): void
    {
        $this->enable();
        $this->failures = 3;
        $this->receive($this->hello());
        for ($i = 0; $i < 3; $i++) {
            $this->travel(5)->seconds();
            app(Sweep::class)->run();
        }
        $this->assertDatabaseHas('v21_session_replies', ['status' => 'failed', 'attempts' => 3]);
        $this->receive($this->hello(2));
        DB::table('v21_session_replies')->where('id', 2)->update(['status' => 'pending', 'lease_token' => (string) Str::uuid(), 'lease_until' => now()->addSecond()]);
        $this->assertSame('skipped', app(ReadyDelivery::class)->dispatch(2));
        $this->travel(2)->seconds();
        $this->assertSame('published', app(ReadyDelivery::class)->dispatch(2));
        $this->travel(30)->seconds();
        $this->assertSame('expired', app(ReadyDelivery::class)->dispatch(2));
    }

    public function test_acl_harness_exact_roles_and_broad_rule_rejection(): void
    {
        $this->enable();
        $rules = Acl::rules();
        $a = 'smart-kandang/coops/1/devices/ESP32_DEVICE_A/integration/v2/signed/';
        $b = str_replace('DEVICE_A', 'DEVICE_B', $a);
        $this->assertContains(['ESP32_DEVICE_A', 'write', $a.'session/hello'], $rules);
        $this->assertContains(['ESP32_DEVICE_A', 'read', $a.'actuator/set'], $rules);
        $this->assertNotContains(['ESP32_DEVICE_A', 'write', $b.'session/hello'], $rules);
        $this->assertNotContains(['ESP32_DEVICE_B', 'write', $a.'actuator/status'], $rules);
        $this->assertNotContains(['poultry-backend', 'write', $a.'ack'], $rules);
        $file = tempnam(sys_get_temp_dir(), 'poultriq-acl-test-');
        try {
            file_put_contents($file, file_get_contents(config('integration_live.acl_file'))."\nuser ESP32_DEVICE_A\ntopic write #\n");
            $this->reject(fn () => Acl::verify($file));
        } finally {
            unlink($file);
        }
    }

    public function test_worker_reconnect_keeps_persistent_subscriptions_and_closes_on_database_failure(): void
    {
        $this->enable();
        $factory = Mockery::mock(Factory::class)->makePartial();
        $receiver = Mockery::mock(Receiver::class);
        $sweep = Mockery::mock(Sweep::class);
        $receiver->shouldReceive('receive')->once()->andThrow(new \RuntimeException('synthetic database unavailable'));
        foreach ([true, false] as $failure) {
            $callback = null;
            $client = Mockery::mock(CommitAwareMqttClient::class);
            $client->shouldReceive('receiveUsing')->once()->andReturnUsing(function ($cb) use (&$callback) {
                $callback = $cb;
            });
            $client->shouldReceive('registerLoopEventHandler')->once();
            $client->shouldReceive('connect')->once()->with(Mockery::type(ConnectionSettings::class), false);
            foreach (['ESP32_DEVICE_A' => ['session/hello', 'ack', 'actuator/status', 'actuator/ack'], 'ESP32_DEVICE_B' => ['session/hello']] as $id => $suffixes) {
                foreach ($suffixes as $suffix) {
                    $client->shouldReceive('subscribe')->once()->with("smart-kandang/coops/1/devices/$id/integration/v2/signed/$suffix", null, 1);
                }
            }
            $client->shouldReceive('loop')->once()->with(true)->andReturnUsing(function () use ($failure, &$callback) {
                if ($failure) {
                    $callback('test', 'test', false);
                }
            });
            $client->shouldReceive('isConnected')->once()->andReturn(true);
            $client->shouldReceive('disconnect')->once();
            $factory->shouldReceive('subscriber')->once()->andReturn($client)->ordered();
        }
        $worker = new Worker($factory, $receiver, $sweep);
        try {
            $worker->session(fn () => false, 1);
            $this->fail('DB exception swallowed');
        } catch (\RuntimeException $e) {
            $this->assertSame('synthetic database unavailable', $e->getMessage());
        }
        $worker->session(fn () => true, 1); // The first failure released the exclusive worker lock.
        $this->assertTrue(true);
    }

    public function test_signed_ingress_rolls_back_database_failure_and_withholds_puback(): void
    {
        $this->enable();
        $client = new class('unused.invalid') extends CommitAwareMqttClient
        {
            public array $acks = [];

            public function deliver($message): void
            {
                $this->handleMessage($message);
            }

            protected function sendPublishAcknowledgement(int $id): void
            {
                $this->acks[] = $id;
            }
        };
        $client->receiveUsing(fn ($topic, $frame, $retained) => app(Receiver::class)->receive($topic, $frame, $retained));
        [$topic, $frame] = $this->signed($this->hello());
        $message = (new Message(MessageType::PUBLISH(), 1))->setMessageId(1)->setTopic($topic)->setContent($frame);
        DB::statement("CREATE TRIGGER fail_signed_receipt BEFORE INSERT ON v2_receipts BEGIN SELECT RAISE(ABORT, 'synthetic DB failure'); END");
        try {
            $client->deliver($message);
            $this->fail('DB write should fail');
        } catch (QueryException) {
            $this->assertSame([], $client->acks);
        }
        $this->assertDatabaseCount('v21_session_replies', 0);
        $this->assertSame([], $this->sent);
        DB::statement('DROP TRIGGER fail_signed_receipt');
        $client->deliver($message);
        $this->assertSame([1], $client->acks);
        $this->assertDatabaseCount('v21_session_replies', 1);
    }

    public function test_current_snapshot_and_admin_authority_rechecked_after_reconnect(): void
    {
        $this->enrollAndConfigure();
        $row = app(Lighting::class)->manual($this->device, $this->admin, (string) Str::uuid(), 1, true, 30);
        $this->onConnect = fn () => $this->stage(expected: 1);
        $this->assertSame('retry', app(Dispatcher::class)->dispatch($row->id));
        $this->assertCount(2, $this->sent); // ready + config, never superseded command.
        $this->assertDatabaseHas('v2_deliveries', ['id' => $row->id, 'status' => 'failed', 'reason' => 'superseded']);
    }

    public function test_cpp_signed_hello_and_php_ready_authenticate_in_both_directions(): void
    {
        $this->enable();
        $runner = getenv('POULTRIQ_NATIVE_V21_RUNNER') ?: base_path('.runtime/phase8-4-e/native_v21_runner.exe');
        if (! is_file($runner)) {
            $this->markTestSkipped('Build the current signed native runner first.');
        }
        $wire = $this->hello();
        $topic = 'smart-kandang/coops/1/devices/ESP32_DEVICE_A/integration/v2/session/hello';
        $input = ['mode' => 'signed', 'topic' => $topic, 'key' => str_repeat('a', 64), 'raw' => CanonicalPayload::encode($wire), 'direction' => 'up'];
        $run = function ($input) use ($runner) {
            $process = new Process([$runner], base_path(), input: json_encode($input)."\n", timeout: 30);
            $process->mustRun();

            return json_decode($process->getOutput(), true);
        };
        $result = $run($input);
        $this->assertTrue($result['ok']);
        $this->assertSame('accepted', app(Receiver::class)->receive($result['topic'], $result['frame'], false));
        $reply = $this->sent[0];
        $result = $run(array_replace($input, ['topic' => str_replace('/signed/', '/', $reply['topic']),
            'raw' => substr($reply['frame'], 65), 'direction' => 'down', 'verify' => $reply['frame']]));
        $this->assertTrue($result['verified']);
    }

    public function test_profile_loader_and_preflight_command_do_not_connect_and_reject_unknown_settings(): void
    {
        $this->enable();
        $file = tempnam(sys_get_temp_dir(), 'poultriq-profile-test-');
        try {
            chmod($file, 0600);
            file_put_contents($file, json_encode(config('integration_live')));
            $this->artisan('integration:v21-staging', ['--profile' => $file, '--preflight' => true])->assertSuccessful();
            $this->assertSame([], $this->sent);
            file_put_contents($file, json_encode(config('integration_live') + ['bypass' => true]));
            $this->reject(fn () => Profile::load($file));
            config(['integration_live.v2_enabled' => false]);
            $this->artisan('integration:v21-staging', ['--preflight' => true])->assertFailed();
            $this->assertSame([], $this->sent);
        } finally {
            unlink($file);
        }
    }

    public function test_live_staging_api_preserves_admin_only_commands_and_reports_capabilities(): void
    {
        $this->enrollAndConfigure();
        $body = ['device_identifier' => $this->device->device_identifier, 'request_id' => (string) Str::uuid(),
            'config_version' => 1, 'desired_state' => true, 'ttl_seconds' => 30];
        $this->asUser($this->user)->postJson($this->uri('light/commands'), $body)->assertForbidden();
        $this->asUser($this->admin)->postJson($this->uri('light/commands'), $body)->assertStatus(202);
        $this->asUser($this->user)->getJson($this->uri('monitoring'))
            ->assertOk()->assertJsonPath('data.physical_commands_enabled', false)
            ->assertJsonPath('data.live_delivery_enabled', false)->assertJsonPath('data.signed_staging_delivery_enabled', true);
        $this->assertCount(2, $this->sent); // API stages only, worker owns delivery.
    }

    public function test_expired_session_and_busy_lease_do_not_starve_other_device_delivery(): void
    {
        $this->enable();
        $this->receive($this->hello());
        $row = $this->stage();
        $this->receive($this->hello(1, 'ESP32_DEVICE_B'));
        $display = app(Display::class)->stage($this->outdoor);
        DB::table('v2_sessions')->where('device_id', $this->device->id)->update(['enrolled_until' => now()]);
        app(Dispatcher::class)->run(1);
        app(Dispatcher::class)->run(1);
        $this->assertDatabaseHas('v2_deliveries', ['id' => $display, 'status' => 'published']);
        DB::table('v2_deliveries')->where('id', $row->id)->update(['next_attempt_at' => now(), 'lease_until' => now()->addSeconds(10), 'lease_token' => (string) Str::uuid()]);
        $this->travel(1)->seconds();
        $next = app(Display::class)->stage($this->outdoor);
        app(Dispatcher::class)->run(1);
        $this->assertDatabaseHas('v2_deliveries', ['id' => $next, 'status' => 'published']);
    }

    public function test_ready_worker_skips_busy_lease_for_other_devices_retry(): void
    {
        $this->enable();
        $this->failures = 2;
        $this->receive($this->hello());
        $this->receive($this->hello(1, 'ESP32_DEVICE_B'));
        DB::table('v21_session_replies')->where('id', 1)->update(['lease_token' => (string) Str::uuid(), 'lease_until' => now()->addSeconds(10)]);
        $this->travel(5)->seconds();
        app(Sweep::class)->run();
        $this->assertDatabaseHas('v21_session_replies', ['id' => 1, 'status' => 'pending']);
        $this->assertDatabaseHas('v21_session_replies', ['id' => 2, 'status' => 'published']);
    }
}
