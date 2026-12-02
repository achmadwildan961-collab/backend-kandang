<?php

namespace App\Services\Integration\V2;

use App\Models\Coop;
use App\Models\Device;
use App\Services\Firmware\StagingIdentity;
use App\Services\Firmware\V2\Contract;
use App\Services\Integration\CanonicalPayload;
use App\Services\Integration\Live\Identity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Internal authenticated boundary. No anonymous MQTT wildcard or HTTP ingest route. */
class Feedback
{
    public function openSession(Device $authenticatedDevice, string $boot, StagingIdentity|Identity|null $identity = null): void
    {
        Boundary::authenticate($authenticatedDevice, $identity);
        Validator::make(['boot' => $boot], ['boot' => 'required|uuid'])->validate();
        DB::transaction(function () use ($authenticatedDevice, $boot, $identity) {
            Coop::whereKey($authenticatedDevice->coop_id)->lockForUpdate()->firstOrFail();
            $device = Device::whereKey($authenticatedDevice->id)->lockForUpdate()->firstOrFail();
            Boundary::authenticate($device, $identity);
            Boundary::require($device->coop_id === $authenticatedDevice->coop_id && $device->type === 'esp32', 'Indoor session scope mismatch.');
            $previous = DB::table('v2_sessions')->where('device_id', $device->id)->where('boot_id', $boot)->first();
            Boundary::require(! $previous || ($previous->current && $previous->coop_id === $device->coop_id), 'Retired boot rejected.');
            if ($previous) {
                return; // Re-authentication is not fresh telemetry or a state reset.
            }
            DB::table('v2_sessions')->where('device_id', $device->id)->update(['current' => false, 'updated_at' => now()]);
            DB::table('v2_sessions')->insert(['coop_id' => $device->coop_id, 'device_id' => $device->id,
                'boot_id' => $boot, 'current' => true, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('v2_reports')->where('device_id', $device->id)->delete();
            DB::table('v2_deliveries')->where('device_id', $device->id)->where('kind', 'light-command')
                ->whereIn('status', ['pending', 'published'])->update(['status' => 'failed', 'reason' => 'boot_changed',
                    'lease_token' => null, 'lease_until' => null, 'updated_at' => now()]);
            $current = app(Configuration::class)->current($device);
            if ($current && Boundary::time($current['expires_at'])->isFuture()) {
                // Only the exact current configuration is recoverable, never blocked drafts or commands.
                DB::table('v2_deliveries')->where('device_id', $device->id)->where('message_id', $current['message_id'])
                    ->whereIn('status', ['pending', 'published', 'acknowledged', 'applied'])
                    ->update(['status' => 'pending', 'attempts' => 0, 'boot_id' => null, 'published_at' => null,
                        'acknowledged_at' => null, 'applied_at' => null, 'lease_token' => null, 'lease_until' => null,
                        'next_attempt_at' => now(), 'updated_at' => now()]);
            }
        }, 3);
    }

    public function ingest(Device $authenticatedDevice, string $topic, array $wire, bool $retained = false, StagingIdentity|Identity|null $identity = null): string
    {
        Boundary::authenticate($authenticatedDevice, $identity);
        Boundary::require(! $retained && in_array($wire['kind'] ?? null, ['ack', 'report'], true), 'Feedback kind/retained rejected.');
        app(Contract::class)->validate($wire['kind'], $wire);
        $sent = Boundary::time($wire['sent_at']);
        Boundary::require($sent->lte(now()) && $sent->gt(now()->subSeconds(config('integration_v2.report_seconds'))), 'Stale/future feedback.');

        return DB::transaction(function () use ($authenticatedDevice, $topic, $wire, $sent, $identity) {
            Coop::whereKey($authenticatedDevice->coop_id)->lockForUpdate()->firstOrFail();
            $device = Device::whereKey($authenticatedDevice->id)->lockForUpdate()->firstOrFail();
            Boundary::authenticate($device, $identity);
            Boundary::require($device->type === 'esp32' && $device->coop_id === $authenticatedDevice->coop_id
                && $wire['coop_id'] === $device->coop_id && $wire['device_identifier'] === $device->device_identifier
                && $topic === Boundary::topic($device, $wire['kind']), 'Feedback scope mismatch.');
            $session = DB::table('v2_sessions')->where('device_id', $device->id)->where('coop_id', $device->coop_id)
                ->where('boot_id', $wire['boot_id'])->where('current', true)->lockForUpdate()->first();
            Boundary::require($session !== null, 'Unknown/retired session.');
            Boundary::require($session->protocol !== 'v2.1' || ($session->enrolled_until && Boundary::time($session->enrolled_until)->isFuture()), 'V2.1 enrollment expired.');
            if ($session->protocol === 'v2.1') {
                $helloAt = DB::table('v21_session_replies')->where('device_id', $device->id)->max('hello_sent_at');
                Boundary::require($helloAt && $sent->gte(Boundary::time($helloAt)), 'Feedback predates enrollment hello.');
            }
            $hash = hash('sha256', CanonicalPayload::encode($wire));
            $receipt = DB::table('v2_receipts')->where('device_id', $device->id)->where('message_id', $wire['message_id'])->first();
            if ($receipt) {
                Boundary::require(hash_equals($receipt->payload_hash, $hash), 'Message ID collision.');

                return 'duplicate'; // Must not refresh heartbeat or advance sequence.
            }
            Boundary::require($wire['sequence'] > $session->last_sequence
                && (! $session->last_feedback_at || $sent->gte(Boundary::time($session->last_feedback_at))), 'Sequence/timestamp replay.');
            $current = app(Configuration::class)->current($device);
            Boundary::require($current !== null && $wire['config_version'] === $current['config_version']
                && Boundary::time($current['expires_at'])->isFuture(), 'Feedback configuration is not current.');
            if ($wire['kind'] === 'ack') {
                $row = DB::table('v2_deliveries')->where('message_id', $wire['configuration_message_id'])->lockForUpdate()->first();
                Boundary::require($row && $row->kind === 'config' && $row->device_id === $device->id && $row->coop_id === $device->coop_id
                    && $row->config_version === $wire['config_version'] && $row->boot_id === $wire['boot_id']
                    && $current['message_id'] === $wire['configuration_message_id'] && hash_equals($current['payload_hash'], $wire['payload_hash'])
                    && $row->attempts > 0 && ($row->published_at || ($row->lease_until && Boundary::time($row->lease_until)->isFuture()))
                    && in_array($row->status, ['pending', 'published', 'acknowledged', 'applied'], true)
                    && ($row->status !== 'applied' || $wire['status'] === 'applied'), 'ACK delivery mismatch/regression.');
                app(Dispatcher::class)->validateCurrent($row, $device, json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR));
                DB::table('v2_deliveries')->where('id', $row->id)->update([
                    'status' => $wire['status'] === 'rejected' ? 'failed' : $wire['status'],
                    'reason' => $wire['status'] === 'rejected' ? 'device_rejected' : null,
                    'acknowledged_at' => $row->acknowledged_at ?? now(),
                    'applied_at' => $wire['status'] === 'applied' ? ($row->applied_at ?? now()) : null,
                    'lease_token' => null, 'lease_until' => null,
                    'next_attempt_at' => now()->addSeconds(config('integration_v2.ack_seconds')), 'updated_at' => now()]);
            } else {
                $configurationDelivery = DB::table('v2_deliveries')->where('message_id', $current['message_id'])->first();
                Boundary::require($configurationDelivery && $configurationDelivery->boot_id === $session->boot_id
                    && $configurationDelivery->attempts > 0
                    && in_array($configurationDelivery->status, ['pending', 'published', 'acknowledged', 'applied'], true)
                    && ($configurationDelivery->published_at || ($configurationDelivery->lease_until && Boundary::time($configurationDelivery->lease_until)->isFuture())),
                    'Report has no matching configuration delivery on this boot.');
                Boundary::require(! ($wire['states']['heater'] === true && $wire['states']['cooling_fan'] === true), 'Thermal interlock violation.');
                DB::table('v2_reports')->updateOrInsert(['device_id' => $device->id], ['coop_id' => $device->coop_id,
                    'boot_id' => $wire['boot_id'], 'config_version' => $wire['config_version'], 'sequence' => $wire['sequence'],
                    'states' => CanonicalPayload::encode($wire['states']), 'reported_at' => $sent, 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('v2_receipts')->insert(['device_id' => $device->id, 'message_id' => $wire['message_id'], 'payload_hash' => $hash, 'created_at' => now()]);
            DB::table('v2_sessions')->where('id', $session->id)->update(['last_sequence' => $wire['sequence'], 'last_feedback_at' => $sent, 'updated_at' => now()]);
            if (! $device->last_seen_at || $sent->gte($device->last_seen_at)) {
                $device->update(['connection_status' => 'online', 'last_seen_at' => $sent]);
            }

            return 'accepted';
        }, 3);
    }
}
