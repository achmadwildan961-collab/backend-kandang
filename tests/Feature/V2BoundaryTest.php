<?php

namespace Tests\Feature;

use App\Services\Firmware\StagingIdentity;
use App\Services\Integration\CanonicalPayload;
use App\Services\Integration\V2\Boundary;
use App\Services\Integration\V2\Dispatcher;
use App\Services\Integration\V2\Display;
use App\Services\Integration\V2\Feedback;
use App\Services\Integration\V2\Lighting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\V2TestCase;

class V2BoundaryTest extends V2TestCase
{
    private function native(array $input): array
    {
        $runner = getenv('POULTRIQ_NATIVE_V2_RUNNER') ?: base_path('.runtime/phase8-4-b/native_v2_runner.exe');
        if (! is_file($runner)) {
            $this->markTestSkipped('Native V2 runner unavailable; cross-runtime integration not verified.');
        }
        $input += ['now' => now()->timestamp, 'coop' => $this->coop->id, 'device' => $this->device->device_identifier,
            'boot' => $this->boot, 'id' => (string) Str::uuid()];
        $process = new Process([$runner], base_path(), input: json_encode($input, JSON_THROW_ON_ERROR)."\n", timeout: 30);
        $process->mustRun();
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($result['ok'], $process->getOutput());

        return $result;
    }

    public function test_backend_outbox_and_firmware_b_parse_ack_report_light_and_lcd_interoperate(): void
    {
        // Existing B host harness fixes boot/message UUIDs; preserve its source.
        $this->boot = '00000000-0000-4000-8000-000000000002';
        app(Feedback::class)->openSession($this->device, $this->boot);
        $row = $this->stage(['lighting_mode' => 'manual']);
        app(Dispatcher::class)->dispatch($row->id);
        $wire = CanonicalPayload::encode($this->transport->messages[0]['payload']);
        $this->native(['mode' => 'parse', 'config' => $wire]);
        $ack = $this->native(['mode' => 'ack', 'config' => $wire, 'sequence' => 1]);
        $this->assertSame('accepted', $this->feedback($ack['payload']));
        $report = $this->native(['mode' => 'report', 'config' => $wire, 'sequence' => 2]);
        $this->reject(fn () => $this->feedback($report['payload'])); // Harness reuses ACK UUID.
        $report['payload']['message_id'] = (string) Str::uuid();
        $this->assertSame('accepted', $this->feedback($report['payload']));
        $this->assertSame([null, null, null, null], array_values($report['payload']['states']));
        $light = app(Lighting::class)->manual($this->device, $this->admin, (string) Str::uuid(), 1, true, 30);
        $parsed = $this->native(['mode' => 'command', 'config' => $wire, 'steps' => [['raw' => $light->payload, 'trusted' => true]]]);
        $this->assertTrue($parsed['results'][0]['accepted']);
        $this->assertTrue($parsed['results'][0]['demand']);
        $this->batch();
        $this->batch(values: ['outdoor_temperature' => 27.5, 'outdoor_humidity' => 60, 'outdoor_light_lux' => 80], device: $this->outdoor);
        $id = app(Display::class)->stage($this->outdoor);
        $display = DB::table('v2_deliveries')->find($id)->payload;
        $lcd = $this->native(['mode' => 'display', 'device' => $this->outdoor->device_identifier, 'raw' => $display]);
        $this->assertStringContainsString('IN:28.0 OUT:27.5', $lcd['line']);
    }

    public function test_authenticated_staging_identity_is_scoped_revocable_and_does_not_enable_publisher(): void
    {
        $this->device->update(['device_identifier' => 'VIRTUAL_INDOOR']);
        config(['integration_v2.simulation' => false, 'firmware.staging.enabled' => true,
            'firmware.staging.virtual_only' => true, 'firmware.staging.integration_enabled' => true,
            'firmware.staging.username' => 'virtual-test', 'firmware.staging.password' => 'synthetic-test-only',
            'firmware.staging.host' => '127.0.0.1', 'firmware.staging.port' => 18884, 'firmware.staging.tls' => false,
            'firmware.staging.scopes' => ['VIRTUAL_INDOOR' => $this->coop->id],
            'firmware.staging.device_password_hashes' => ['VIRTUAL_INDOOR' => password_hash('synthetic-device-only', PASSWORD_BCRYPT, ['cost' => 4])]]);
        $this->reject(fn () => StagingIdentity::authenticate('VIRTUAL_INDOOR', 'wrong'));
        $identity = StagingIdentity::authenticate('VIRTUAL_INDOOR', 'synthetic-device-only');
        $boot = (string) Str::uuid();
        app(Feedback::class)->openSession($identity->device(), $boot, $identity);
        $this->assertDatabaseHas('v2_sessions', ['boot_id' => $boot, 'last_feedback_at' => null]);
        $this->assertFalse(Boundary::canPublish());
        $this->reject(fn () => app(Feedback::class)->openSession($this->outdoor, (string) Str::uuid(), $identity));
        config(['firmware.staging.scopes' => ['VIRTUAL_INDOOR' => $this->otherCoop->id]]);
        $this->reject(fn () => app(Feedback::class)->openSession($this->device, $boot, $identity));
        $this->assertSame([], $this->transport->messages);
    }

    public function test_tampered_outbox_and_unpublished_report_are_rejected_before_network_or_heartbeat(): void
    {
        $row = $this->stage();
        $this->reject(fn () => $this->feedback($this->wire('report')));
        $wire = json_decode($row->payload, true);
        $wire['settings']['heater_on'] = 20;
        DB::table('v2_deliveries')->where('id', $row->id)->update(['payload' => json_encode($wire)]);
        $this->assertSame('failed', app(Dispatcher::class)->dispatch($row->id));
        $this->assertSame([], $this->transport->messages);
        $this->assertDatabaseCount('v2_receipts', 0);
        $this->assertDatabaseCount('v2_reports', 0);
    }

    public function test_ack_during_publish_cannot_be_overwritten_and_budget_timeout_is_bounded(): void
    {
        // Fake transport is intentionally final; simulate a crash after claim instead of
        // replacing it with an unrestricted transport that could defeat the safety gate.
        $row = $this->stage();
        DB::table('v2_deliveries')->where('id', $row->id)->update(['attempts' => 1, 'boot_id' => $this->boot,
            'lease_token' => (string) Str::uuid(), 'lease_until' => now()->addSeconds(10)]);
        $this->feedback($this->wire());
        $this->assertSame('skipped', app(Dispatcher::class)->dispatch($row->id));
        $this->assertDatabaseHas('v2_deliveries', ['id' => $row->id, 'status' => 'applied', 'lease_token' => null]);
        $next = $this->stage([], 1);
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame('published', app(Dispatcher::class)->dispatch($next->id));
            $this->travel(30)->seconds();
        }
        $this->assertSame('failed', app(Dispatcher::class)->dispatch($next->id));
        $this->assertDatabaseHas('v2_deliveries', ['id' => $next->id, 'reason' => 'ack_timeout', 'attempts' => 3]);
        $this->assertSame($this->transport->messages[0]['payload'], $this->transport->messages[2]['payload']);
    }

    public function test_completed_display_history_cannot_starve_new_configuration_in_bounded_sweep(): void
    {
        $this->applied();
        $display = app(Display::class)->stage($this->outdoor);
        app(Dispatcher::class)->dispatch($display);
        $historical = (array) DB::table('v2_deliveries')->find($display);
        unset($historical['id']);
        for ($i = 0; $i < 105; $i++) {
            $historical['message_id'] = (string) Str::uuid();
            DB::table('v2_deliveries')->insert($historical);
        }
        $next = $this->stage([], 1);
        app(Dispatcher::class)->run();
        $this->assertDatabaseHas('v2_deliveries', ['id' => $next->id, 'status' => 'published']);
        $this->assertCount(3, $this->transport->messages);
    }
}
