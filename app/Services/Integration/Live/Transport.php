<?php

namespace App\Services\Integration\Live;

use App\Models\Device;
use App\Services\Firmware\V21\Contract;
use App\Services\Integration\CanonicalPayload;
use App\Services\Integration\V2\Boundary;
use App\Services\Integration\V2\Dispatcher;
use App\Services\Integration\V21\Ingress;
use Illuminate\Support\Facades\DB;

class Transport
{
    public function __construct(private Factory $factory) {}

    public function publish(string $topic, array $wire, bool $retained, string $id): void
    {
        $this->validate($topic, $wire, $retained, $id);
        $client = $this->factory->publisher();
        try {
            $client->connect($this->factory->settings(), true);
            // Connect may take time: recheck revocation/expiry/current boot immediately before send.
            $key = $this->validate($topic, $wire, $retained, $id);
            $frame = Envelope::frame($topic, CanonicalPayload::encode($wire), 'down', $key);
            Boundary::require(strlen($frame) <= 2048, 'Outbound frame too large.');
            $client->publish(str_replace('/v2/', '/v2/signed/', $topic), $frame, 1, $retained);
            $client->loop(true, true, 2);
            if (! $client->brokerAcknowledged()) {
                throw new \RuntimeException('Broker acknowledgement timeout.');
            }
        } catch (\Throwable) {
            throw new \RuntimeException('Signed staging delivery failed.');
        } finally {
            try {
                if ($client->isConnected()) {
                    $client->disconnect();
                }
            } catch (\Throwable) {
            }
        }
    }

    private function validate(string $topic, array $wire, bool $retained, string $id): string
    {
        Preflight::check();
        Boundary::require(DB::transactionLevel() === 0, 'Uncommitted publication rejected.');
        $d = config('integration_live.devices')[$wire['device_identifier'] ?? ''] ?? null;
        $device = $d ? Device::where('device_identifier', $wire['device_identifier'])->first() : null;
        Boundary::require($device && $device->coop_id === $d['coop_id'] && $device->type === $d['type']
            && $wire['coop_id'] === $device->coop_id, 'Outbound identity revoked.');
        $ready = ($wire['kind'] ?? '') === 'session_ready';
        $row = $ready ? DB::table('v21_session_replies')->where('device_id', $device->id)->where('hello_message_id', $wire['hello_message_id'] ?? '')->first()
            : DB::table('v2_deliveries')->where('message_id', $id)->first();
        Boundary::require($row && $row->transport_channel === 'signed_staging' && $row->lease_token
            && Boundary::time($row->lease_until)->isFuture() && $row->device_id === $device->id
            && hash_equals($row->payload_hash, hash('sha256', CanonicalPayload::encode($wire))), 'Outbound lease/integrity rejected.');
        $session = DB::table('v2_sessions')->where('device_id', $device->id)->where('coop_id', $device->coop_id)->where('current', true)->first();
        Boundary::require($session && $session->protocol === 'v2.1', 'Enrolled V2.1 boot required.');
        if ($ready) {
            app(Contract::class)->validate('session-ready', $wire, now()->timestamp);
            Boundary::require(! $retained && $wire['message_id'] === $id && $wire['boot_id'] === $session->boot_id
                && Boundary::time($row->hello_sent_at)->gt(now()->subSeconds(30))
                && DB::table('v21_session_replies')->where('device_id', $device->id)->max('id') === $row->id
                && $topic === Ingress::topic($device, 'session-ready'), 'Ready scope/challenge rejected.');
        } else {
            Boundary::require($session->enrolled_until && Boundary::time($session->enrolled_until)->isFuture()
                && ($row->kind === 'display' || $row->boot_id === $session->boot_id)
                && $topic === Boundary::topic($device, $row->kind) && $retained === ($row->kind === 'config')
                && in_array($row->status, ['pending', 'published', 'acknowledged'], true), 'Delivery session/topic rejected.');
            app(Dispatcher::class)->validateCurrent($row, $device, $wire);
            if ($row->kind !== 'config') {
                Boundary::require(DB::table('v2_deliveries')->where('device_id', $device->id)->where('kind', $row->kind)->max('id') === $row->id,
                    'Superseded transient snapshot.');
            }
        }

        return $d['key'];
    }
}
