<?php

namespace App\Services\Integration\V2;

use App\Jobs\DrainV2Integrations;
use App\Models\Coop;
use App\Models\Device;
use App\Models\User;
use App\Services\Firmware\V2\Contract;
use App\Services\Integration\CanonicalPayload;
use App\Services\Integration\Live\Channel;
use App\Services\Integration\LocalLighting\Policy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Configuration
{
    public function save(Coop $coop, Device $device, array $settings, int $expected, int $ttl, User $actor): array
    {
        return DB::transaction(function () use ($coop, $device, $settings, $expected, $ttl, $actor) {
            Coop::whereKey($coop->id)->lockForUpdate()->firstOrFail();
            $locked = Device::whereKey($device->id)->lockForUpdate()->firstOrFail();
            Boundary::require($actor->fresh()->canAccessCoop($coop) && $actor->fresh()->isAdmin(), 'Admin authorization required.');
            Boundary::require($locked->coop_id === $coop->id && $locked->type === 'esp32', 'Indoor device scope required.');
            Boundary::require(! Policy::owns($locked), 'Local AUTO device cannot receive demo configuration.');
            $old = DB::table('v2_configurations')->where('device_id', $locked->id)->first();
            abort_if(($old?->config_version ?? 0) !== $expected, 409, 'V2 configuration version conflict.');
            $wire = ['schema_version' => 2, 'contract' => 'phase8_4_demo_v2', 'coop_id' => $coop->id,
                'device_identifier' => $locked->device_identifier, 'kind' => 'configuration', 'message_id' => (string) Str::uuid(),
                'config_version' => $expected + 1, 'settings' => $settings, 'generated_at' => Boundary::stamp(),
                'expires_at' => now()->addSeconds($ttl)->utc()->format('Y-m-d\TH:i:s\Z')];
            $wire['payload_hash'] = Contract::hash($wire);
            app(Contract::class)->configuration($wire, now()->timestamp, $coop->id, $locked->device_identifier,
                $old && $old->coop_id === $coop->id ? json_decode($old->payload, true, flags: JSON_THROW_ON_ERROR) : null);
            DB::table('v2_configurations')->updateOrInsert(['device_id' => $locked->id], ['coop_id' => $coop->id,
                'config_version' => $wire['config_version'], 'payload' => CanonicalPayload::encode($wire),
                'created_at' => $old?->created_at ?? now(), 'updated_at' => now()]);
            DB::table('v2_deliveries')->where('device_id', $locked->id)->whereIn('kind', ['config', 'light-command'])
                ->whereIn('status', ['pending', 'published', 'acknowledged'])
                ->update(['status' => 'failed', 'reason' => 'superseded', 'lease_token' => null, 'lease_until' => null, 'updated_at' => now()]);
            $id = $this->stage($locked, 'config', $wire, $actor->id);

            return ['configuration' => $wire, 'delivery_id' => $id, 'physical_commands_enabled' => false];
        }, 3);
    }

    public function current(Device $device): ?array
    {
        $row = DB::table('v2_configurations')->where('device_id', $device->id)->where('coop_id', $device->coop_id)->first();

        return $row ? json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR) : null;
    }

    public function stage(Device $device, string $kind, array $wire, ?int $actor = null): int
    {
        Boundary::require(DB::transactionLevel() > 0, 'Outbox requires transaction.');
        if (in_array($kind, ['lighting-mode', 'lighting-command'], true)) {
            app(\App\Services\Integration\LocalLighting\Contract::class)->validate($wire, now()->timestamp);
            Boundary::require($wire['kind'] === str_replace('-', '_', $kind), 'Local outbox kind mismatch.');
        } else {
            app(Contract::class)->validate($kind, $wire);
        }
        Boundary::require($wire['coop_id'] === $device->coop_id && $wire['device_identifier'] === $device->device_identifier,
            'Outbox device mismatch.');
        $id = DB::table('v2_deliveries')->insertGetId(['coop_id' => $device->coop_id, 'device_id' => $device->id,
            'transport_channel' => Channel::name(), 'requested_by' => $actor, 'kind' => $kind, 'message_id' => $wire['message_id'] ?? $wire['request_id'] ?? (string) Str::uuid(),
            'config_version' => $wire['config_version'] ?? null, 'boot_id' => $wire['boot_id'] ?? null,
            'payload' => CanonicalPayload::encode($wire), 'payload_hash' => hash('sha256', CanonicalPayload::encode($wire)),
            'status' => Channel::enabled() ? 'pending' : 'blocked', 'reason' => Channel::enabled() ? null : 'live_transport_unverified',
            'expires_at' => Boundary::time($wire['expires_at']), 'next_attempt_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        if (Boundary::canPublish()) {
            DrainV2Integrations::dispatch()->afterCommit();
        }

        return $id;
    }
}
