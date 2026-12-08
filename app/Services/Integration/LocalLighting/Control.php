<?php

namespace App\Services\Integration\LocalLighting;

use App\Models\Coop;
use App\Models\Device;
use App\Models\User;
use App\Services\Integration\CanonicalPayload;
use App\Services\Integration\IntegrationPolicy;
use App\Services\Integration\V2\Boundary;
use App\Services\Integration\V2\Configuration;
use Illuminate\Support\Facades\DB;

class Control
{
    public function state(Device $device): ?object
    {
        return DB::table('local_lighting_states')->where('device_id', $device->id)->where('coop_id', $device->coop_id)->first();
    }

    public function session(Device $device): ?object
    {
        return DB::table('v2_sessions')->where('device_id', $device->id)->where('coop_id', $device->coop_id)->where('current', true)->first();
    }

    public function enrolled(Device $device): bool
    {
        $s = $this->session($device);

        return $s && $s->protocol === 'v2.1' && $s->enrolled_until && Boundary::time($s->enrolled_until)->isFuture();
    }

    public function report(Device $device): ?array
    {
        $state = $this->state($device);
        $r = $state?->report ? json_decode($state->report, true) : null;

        return $r && $r['boot_id'] === $this->session($device)?->boot_id && $this->enrolled($device)
            && IntegrationPolicy::online($device) && Boundary::time($r['sent_at'])->lte(now())
            && Boundary::time($r['expires_at'])->isFuture() ? $r : null;
    }

    public function mode(Device $device, User $actor, string $id, int $expected, string $mode, int $ttl): object
    {
        return $this->stage($device, $actor, $id, $expected, $mode, $ttl, null);
    }

    public function command(Device $device, User $actor, string $id, int $revision, bool $desired, int $ttl): object
    {
        return $this->stage($device, $actor, $id, $revision, 'manual', $ttl, $desired);
    }

    private function stage(Device $device, User $actor, string $id, int $revision, string $mode, int $ttl, ?bool $desired): object
    {
        return DB::transaction(function () use ($device, $actor, $id, $revision, $mode, $ttl, $desired) {
            Coop::whereKey($device->coop_id)->lockForUpdate()->firstOrFail();
            $d = Device::whereKey($device->id)->lockForUpdate()->firstOrFail();
            abort_unless($actor->fresh()?->isAdmin() && $actor->fresh()->canAccessCoop($d->coop), 403);
            Boundary::require($d->coop_id === $device->coop_id && $d->type === 'esp32', 'Lighting scope changed.');
            abort_unless(Policy::approved($d), 409, 'Local lighting protocol not approved for isolated staging.');
            Boundary::require($ttl >= 1 && $ttl <= 30 && $revision >= 1 && $revision < 2147483647, 'Lighting revision/TTL invalid.');
            $kind = $desired === null ? 'lighting-mode' : 'lighting-command';
            $duplicate = DB::table('v2_deliveries')->where('message_id', $id)->first();
            if ($duplicate) {
                $old = json_decode($duplicate->payload, true);
                Boundary::require($duplicate->device_id === $d->id && $duplicate->coop_id === $d->coop_id
                    && $duplicate->requested_by === $actor->id && $duplicate->kind === $kind
                    && $duplicate->requested_ttl_seconds === $ttl && $old['mode'] === $mode
                    && $old['lighting_revision'] === $revision + ($desired === null ? 1 : 0)
                    && ($old['desired_state'] ?? null) === $desired, 'Request ID collision.');

                return $duplicate; // History only; no renewed lease or physical replay.
            }
            $state = $this->state($d);
            Boundary::require($this->enrolled($d) && $this->report($d) !== null && $state, 'Fresh enrolled protocol report required.');
            abort_unless($state->lighting_revision === $revision, 409, 'Lighting revision conflict.');
            if ($desired !== null) {
                Boundary::require($this->manualReady($d, $state), 'Manual mode lease not acknowledged or expired.');
            }
            $previous = DB::table('v2_deliveries')->where('device_id', $d->id)->whereIn('kind', ['lighting-mode', 'lighting-command'])->latest('id')->first();
            abort_if($previous && Boundary::time(json_decode($previous->payload, true)['generated_at'])->timestamp >= now()->timestamp,
                429, 'At most one new lighting request per second.');
            $session = $this->session($d);
            $deadline = now()->addSeconds($ttl)->min(Boundary::time($session->enrolled_until))
                ->min(Boundary::time(config('local_lighting.devices')[$d->device_identifier]['expires_at']));
            if ($desired !== null) {
                $deadline = $deadline->min(Boundary::time($state->lease_expires_at));
            }
            Boundary::require($deadline->timestamp > now()->timestamp, 'Authority expired.');
            $wire = ['schema_version' => 1, 'contract' => Contract::MARKER, 'kind' => str_replace('-', '_', $kind),
                'coop_id' => $d->coop_id, 'device_identifier' => $d->device_identifier, 'request_id' => $id,
                'boot_id' => $session->boot_id, 'lighting_revision' => $revision + ($desired === null ? 1 : 0),
                'mode' => $mode, 'generated_at' => Boundary::stamp(), 'expires_at' => $deadline->utc()->format('Y-m-d\TH:i:s\Z')];
            if ($desired !== null) {
                $wire += ['actuator' => 'light', 'desired_state' => $desired];
            } else {
                DB::table('local_lighting_states')->where('id', $state->id)->update(['lighting_revision' => $wire['lighting_revision'],
                    'requested_mode' => $mode, 'mode_request_id' => $id, 'boot_id' => $session->boot_id,
                    'lease_expires_at' => $mode === 'manual' ? $deadline : null, 'updated_at' => now()]);
            }
            DB::table('v2_deliveries')->where('device_id', $d->id)->whereIn('kind', $desired === null ? ['lighting-mode', 'lighting-command'] : ['lighting-command'])
                ->whereIn('status', ['pending', 'published', 'acknowledged'])->update(['status' => 'failed', 'reason' => 'superseded',
                    'lease_token' => null, 'lease_until' => null, 'updated_at' => now()]);
            $rowId = app(Configuration::class)->stage($d, $kind, $wire, $actor->id);
            DB::table('v2_deliveries')->where('id', $rowId)->update(['requested_ttl_seconds' => $ttl]);

            return DB::table('v2_deliveries')->find($rowId);
        }, 3);
    }

    public function manualReady(Device $device, object $state): bool
    {
        $ack = $state->mode_request_id ? DB::table('local_lighting_acks')->where('device_id', $device->id)->where('request_id', $state->mode_request_id)->first() : null;
        $w = $ack ? json_decode($ack->payload, true) : null;

        return $state->requested_mode === 'manual' && $state->boot_id === $this->session($device)?->boot_id
            && $state->lease_expires_at && Boundary::time($state->lease_expires_at)->isFuture()
            && $w && in_array($w['status'], ['accepted', 'applied'], true);
    }

    public function validateDelivery(object $row, Device $device, array $wire): void
    {
        app(Contract::class)->validate($wire, now()->timestamp);
        $state = $this->state($device);
        $session = $this->session($device);
        $actor = User::find($row->requested_by);
        Boundary::require(Policy::approved($device) && $actor && $actor->isAdmin() && $actor->canAccessCoop($device->coop)
            && $row->device_id === $device->id && $row->coop_id === $device->coop_id && $wire['coop_id'] === $device->coop_id
            && $wire['device_identifier'] === $device->device_identifier && $wire['request_id'] === $row->message_id
            && $row->kind === str_replace('_', '-', $wire['kind']) && $row->boot_id === $wire['boot_id']
            && hash_equals($row->payload_hash, hash('sha256', CanonicalPayload::encode($wire))), 'Lighting delivery authorization/integrity rejected.');
        Boundary::require($state && $this->enrolled($device) && $this->report($device) && $wire['boot_id'] === $session->boot_id
            && $wire['lighting_revision'] === $state->lighting_revision && $wire['mode'] === $state->requested_mode,
            'Lighting revision/session/report changed.');
        if ($wire['kind'] === 'lighting_mode') {
            Boundary::require($state->mode_request_id === $wire['request_id'], 'Superseded mode.');
        } else {
            Boundary::require($this->manualReady($device, $state)
                && Boundary::time($wire['expires_at'])->lte(Boundary::time($state->lease_expires_at))
                && DB::table('v2_deliveries')->where('device_id', $device->id)->where('kind', 'lighting-command')->max('id') === $row->id,
                'Manual lease unavailable or superseded.');
        }
    }
}
