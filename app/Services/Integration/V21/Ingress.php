<?php

namespace App\Services\Integration\V21;

use App\Models\Coop;
use App\Models\Device;
use App\Services\Firmware\StagingIdentity;
use App\Services\Firmware\V21\Contract;
use App\Services\Integration\CanonicalPayload;
use App\Services\Integration\Live\Channel;
use App\Services\Integration\Live\Identity;
use App\Services\Integration\Live\Preflight;
use App\Services\Integration\Live\ReadyDelivery;
use App\Services\Integration\MqttTransport;
use App\Services\Integration\V2\Boundary;
use App\Services\Integration\V2\Configuration;
use App\Services\Integration\V2\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Trusted internal adapter only. Publisher identity must never come from JSON. */
class Ingress
{
    public static function topic(Device $device, string $kind): string
    {
        $suffix = ['session-hello' => 'session/hello', 'session-ready' => 'session/ready', 'actuator-ack' => 'actuator/ack'][$kind];

        return "smart-kandang/coops/{$device->coop_id}/devices/{$device->device_identifier}/integration/v2/$suffix";
    }

    public function ingest(Device $authenticatedDevice, string $topic, array $wire, bool $retained = false, StagingIdentity|Identity|null $identity = null): array
    {
        Boundary::authenticate($authenticatedDevice, $identity);
        $kind = ['session_hello' => 'session-hello', 'command_ack' => 'actuator-ack'][$wire['kind'] ?? ''] ?? null;
        Boundary::require(! $retained && $kind !== null, 'V2.1 inbound kind/retained rejected.');
        app(Contract::class)->validate($kind, $wire, now()->timestamp);

        return DB::transaction(function () use ($authenticatedDevice, $identity, $wire, $topic, $kind) {
            Coop::whereKey($authenticatedDevice->coop_id)->lockForUpdate()->firstOrFail();
            $device = Device::whereKey($authenticatedDevice->id)->lockForUpdate()->firstOrFail();
            Boundary::authenticate($device, $identity);
            Boundary::require($device->coop_id === $authenticatedDevice->coop_id && $wire['coop_id'] === $device->coop_id
                && $wire['device_identifier'] === $device->device_identifier && $topic === self::topic($device, $kind), 'V2.1 scope mismatch.');
            $session = DB::table('v2_sessions')->where('device_id', $device->id)->where('boot_id', $wire['boot_id'])->first();
            Boundary::require(! $session || ($session->current && $session->coop_id === $device->coop_id), 'Retired boot.');
            if ($kind === 'actuator-ack') {
                Boundary::require($session && $session->protocol === 'v2.1' && $session->enrolled_until
                    && Boundary::time($session->enrolled_until)->isFuture(), 'Enrollment expired.');
            }
            $hash = hash('sha256', CanonicalPayload::encode($wire));
            $receipt = DB::table('v2_receipts')->where('device_id', $device->id)->where('message_id', $wire['message_id'])->first();
            if ($receipt) {
                Boundary::require($session !== null && hash_equals($receipt->payload_hash, $hash), 'V2.1 ID collision.');
                $reply = $kind === 'session-hello' ? DB::table('v21_session_replies')->where('hello_message_id', $wire['message_id'])->first() : null;
                if ($reply) {
                    DB::afterCommit(fn () => $this->publishReady($reply->id));
                }

                return ['result' => 'duplicate', 'ready' => $reply ? json_decode($reply->payload, true) : null];
            }
            Boundary::require(! $session || ($wire['sequence'] > $session->last_sequence
                && (! $session->last_feedback_at || Boundary::time($wire['sent_at'])->gte(Boundary::time($session->last_feedback_at)))), 'V2.1 sequence/time replay.');
            $ready = null;
            if ($kind === 'session-hello') {
                $last = DB::table('v21_session_replies')->where('device_id', $device->id)->latest('id')->first();
                Boundary::require(! $last || Boundary::time($wire['sent_at'])->gt(Boundary::time($last->hello_sent_at)), 'Hello timestamp replay.');
                if (! $session) {
                    DB::table('v2_sessions')->where('device_id', $device->id)->update(['current' => false]);
                    $id = DB::table('v2_sessions')->insertGetId(['device_id' => $device->id, 'coop_id' => $device->coop_id,
                        'boot_id' => $wire['boot_id'], 'current' => true, 'protocol' => 'v2.1', 'created_at' => now(), 'updated_at' => now()]);
                    $session = DB::table('v2_sessions')->find($id);
                    DB::table('v2_reports')->where('device_id', $device->id)->delete();
                    DB::table('v2_deliveries')->where('device_id', $device->id)->whereIn('kind', ['light-command', 'lighting-mode', 'lighting-command'])
                        ->whereIn('status', ['pending', 'published', 'acknowledged'])->update(['status' => 'failed', 'reason' => 'boot_changed',
                            'lease_token' => null, 'lease_until' => null, 'updated_at' => now()]);
                    $config = app(Configuration::class)->current($device);
                    if ($config && Boundary::time($config['expires_at'])->isFuture()) {
                        DB::table('v2_deliveries')->where('message_id', $config['message_id'])->whereIn('status', ['pending', 'published', 'acknowledged', 'applied'])
                            ->update(['status' => 'pending', 'attempts' => 0, 'boot_id' => null, 'published_at' => null,
                                'acknowledged_at' => null, 'applied_at' => null, 'lease_token' => null, 'lease_until' => null,
                                'next_attempt_at' => now(), 'updated_at' => now()]);
                    }
                }
                $ready = ['schema_version' => 2, 'contract' => 'phase8_4_demo_v2_1', 'kind' => 'session_ready',
                    'coop_id' => $device->coop_id, 'device_identifier' => $device->device_identifier, 'message_id' => (string) Str::uuid(),
                    'boot_id' => $wire['boot_id'], 'sequence' => $wire['sequence'], 'hello_message_id' => $wire['message_id'],
                    'sent_at' => Boundary::stamp(), 'expires_at' => now()->addSeconds(120)->utc()->format('Y-m-d\TH:i:s\Z')];
                app(Contract::class)->validate('session-ready', $ready, now()->timestamp);
                Boundary::require(! DB::table('v21_session_replies')->where('hello_message_id', $wire['message_id'])->exists(), 'Hello ID already used.');
                $replyId = DB::table('v21_session_replies')->insertGetId(['device_id' => $device->id, 'coop_id' => $device->coop_id,
                    'boot_id' => $wire['boot_id'], 'hello_message_id' => $wire['message_id'], 'hello_sent_at' => Boundary::time($wire['sent_at']),
                    'payload' => CanonicalPayload::encode($ready), 'payload_hash' => hash('sha256', CanonicalPayload::encode($ready)),
                    'transport_channel' => Channel::name(),
                    'status' => Channel::enabled() ? 'pending' : 'blocked',
                    'expires_at' => Boundary::time($ready['expires_at']), 'created_at' => now(), 'updated_at' => now()]);
                DB::table('v2_sessions')->where('id', $session->id)->update(['protocol' => 'v2.1']);
                DB::afterCommit(fn () => $this->publishReady($replyId));
            } else {
                Boundary::require($device->type === 'esp32' && $session && $session->protocol === 'v2.1'
                    && $session->enrolled_until && Boundary::time($session->enrolled_until)->isFuture(), 'Enrolled Indoor session required.');
                $helloTime = DB::table('v21_session_replies')->where('device_id', $device->id)->max('hello_sent_at');
                Boundary::require($helloTime && Boundary::time($wire['sent_at'])->gte(Boundary::time($helloTime)), 'ACK predates hello.');
                $row = DB::table('v2_deliveries')->where('message_id', $wire['request_id'])->first();
                Boundary::require($row && $row->kind === 'light-command' && $row->device_id === $device->id && $row->coop_id === $device->coop_id
                    && $row->boot_id === $wire['boot_id'] && $row->config_version === $wire['config_version']
                    && in_array($row->status, ['pending', 'published'], true) && $row->attempts > 0
                    && ($row->published_at || ($row->lease_until && Boundary::time($row->lease_until)->isFuture()))
                    && Boundary::time($row->expires_at)->isFuture() && Boundary::time($wire['expires_at'])->lte(Boundary::time($row->expires_at)), 'ACK command mismatch/expired.');
                $command = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
                Boundary::require(Boundary::time($wire['sent_at'])->gte(Boundary::time($command['generated_at']))
                    && DB::table('v2_deliveries')->where('device_id', $device->id)->where('kind', 'light-command')->max('id') === $row->id,
                    'ACK predates or targets superseded command.');
                app(Dispatcher::class)->validateCurrent($row, $device, $command);
                Boundary::require($wire['status'] !== 'applied', 'Physical driver disabled; applied ACK unsupported before hardware acceptance.');
                $previous = DB::table('v21_command_acks')->where('device_id', $device->id)->where('request_id', $wire['request_id'])->first();
                Boundary::require(! $previous || $previous->status === 'accepted' || $wire['status'] === $previous->status, 'Terminal command ACK regression.');
                DB::table('v21_command_acks')->updateOrInsert(['device_id' => $device->id, 'request_id' => $wire['request_id']],
                    ['coop_id' => $device->coop_id, 'boot_id' => $wire['boot_id'], 'config_version' => $wire['config_version'],
                        'status' => $wire['status'], 'reason' => $wire['reason'], 'desired_state' => $command['desired_state'],
                        'gpio_state' => null, 'sent_at' => Boundary::time($wire['sent_at']), 'expires_at' => Boundary::time($row->expires_at),
                        'created_at' => $previous?->created_at ?? now(), 'updated_at' => now()]);
                // Command ACK never writes v2_reports, config ACK timestamps, or physical state.
                DB::table('v2_sessions')->where('id', $session->id)->update(['last_feedback_at' => Boundary::time($wire['sent_at'])]);
            }
            DB::table('v2_sessions')->where('id', $session->id)->update(['last_sequence' => $wire['sequence'], 'updated_at' => now()]);
            DB::table('v2_receipts')->insert(['device_id' => $device->id, 'message_id' => $wire['message_id'], 'payload_hash' => $hash, 'created_at' => now()]);

            return ['result' => 'accepted', 'ready' => $ready];
        }, 3);
    }

    public function publishReady(int $id): string
    {
        if (! Boundary::canPublish() && Preflight::enabled()) {
            return app(ReadyDelivery::class)->dispatch($id);
        }
        if (! Boundary::canPublish() || DB::transactionLevel() !== 0) {
            return 'blocked';
        }
        $row = DB::table('v21_session_replies')->find($id);
        if (! $row || $row->transport_channel !== 'simulation' || $row->attempts >= 3 || ! in_array($row->status, ['pending', 'published'], true)) {
            return 'skipped';
        }
        $device = Device::find($row->device_id);
        $session = DB::table('v2_sessions')->where('device_id', $row->device_id)->where('coop_id', $row->coop_id)->where('boot_id', $row->boot_id)->where('current', true)->first();
        if (! $device || $device->coop_id !== $row->coop_id || ! $session || Boundary::time($row->expires_at)->lte(now())
            || DB::table('v21_session_replies')->where('device_id', $device->id)->max('id') !== $id) {
            return 'expired_or_superseded';
        }
        $wire = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
        app(Contract::class)->validate('session-ready', $wire, now()->timestamp);
        Boundary::require(hash_equals($row->payload_hash, hash('sha256', CanonicalPayload::encode($wire))), 'Ready integrity mismatch.');
        Boundary::require($wire['device_identifier'] === $device->device_identifier && $wire['coop_id'] === $device->coop_id
            && $wire['boot_id'] === $session->boot_id, 'Ready scope changed.');
        try {
            if (! DB::table('v21_session_replies')->where('id', $id)->where('attempts', '<', 3)->increment('attempts')) {
                return 'exhausted';
            }
            app(MqttTransport::class)->publish(self::topic($device, 'session-ready'), $wire, false, $wire['message_id']);
        } catch (\RuntimeException) {
            return 'retry'; // A duplicate fresh hello retries the same immutable response.
        }
        DB::table('v21_session_replies')->where('id', $id)->update(['status' => 'published', 'updated_at' => now()]);
        DB::table('v2_sessions')->where('id', $session->id)->where('current', true)->update(['enrolled_until' => $row->expires_at]);

        return 'published';
    }
}
