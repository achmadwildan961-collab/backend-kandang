<?php

namespace App\Services\Integration\V2;

use App\Models\Coop;
use App\Models\Device;
use App\Models\User;
use App\Services\Bh1750Telemetry;
use App\Services\Calibration\BenchConfiguration;
use App\Services\Firmware\V2\Contract;
use App\Services\Integration\Live\Channel;
use App\Services\Integration\LocalLighting\Policy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Lighting
{
    public function manual(Device $device, User $actor, string $requestId, int $version, bool $desired, int $ttl): object
    {
        Boundary::require(! Policy::owns($device), 'Local lighting requires explicit protocol/revision.');
        abort_unless(Channel::enabled(), 409, 'V2 commands blocked pending transport and hardware acceptance.');
        Boundary::require($actor->fresh()->isAdmin() && $actor->fresh()->canAccessCoop($device->coop), 'Active Admin required.');

        return $this->stage($device, $requestId, $version, $desired, $ttl, 'manual', $actor);
    }

    public function automatic(Device $device): ?object
    {
        if (Policy::owns($device)) {
            return null;
        }
        if (app(BenchConfiguration::class)->enabled($device->coop)) {
            return null; // New policy is backend preview only; V2 cannot express its power budget.
        }
        if (! Channel::enabled()) {
            return null;
        }
        $config = app(Configuration::class)->current($device);
        if (! $config || $config['settings']['lighting_mode'] !== 'auto') {
            return null;
        }
        $lux = app(Bh1750Telemetry::class)->latest($device->coop);
        if (($lux['status'] ?? null) !== 'fresh' || ! isset($lux['recorded_at'])
            || Boundary::time($lux['recorded_at'])->lte(now()->subSeconds(min(30, $config['settings']['freshness_seconds'])))) {
            return null;
        }
        $previous = DB::table('v2_deliveries')->where('device_id', $device->id)->where('coop_id', $device->coop_id)
            ->where('kind', 'light-command')->latest('id')->first();
        $last = $previous ? json_decode($previous->payload, true) : null;
        // Renew before TTL only while the same live source remains valid; no indefinite hold.
        if ($last && Boundary::time($last['generated_at'])->gt(now()->subSeconds(10))) {
            return null;
        }
        $session = DB::table('v2_sessions')->where('device_id', $device->id)->where('current', true)->first();
        $hold = $last && $last['mode'] === 'auto' && $last['config_version'] === $config['config_version']
            && $last['boot_id'] === $session?->boot_id && Boundary::time($last['expires_at'])->isFuture()
            && in_array($previous->status, ['pending', 'published'], true) ? $last['desired_state'] : null;
        $desired = $lux['value'] < $config['settings']['min_lux'] ? true
            : ($lux['value'] > $config['settings']['max_lux'] ? false : $hold);
        if ($desired === null) {
            return null;
        }

        $ttl = min(30, Boundary::time($lux['recorded_at'])->timestamp + min(30, $config['settings']['freshness_seconds']) - now()->timestamp);

        return $ttl > 0 ? $this->stage($device, (string) Str::uuid(), $config['config_version'], $desired, $ttl, 'auto') : null;
    }

    private function stage(Device $device, string $requestId, int $version, bool $desired, int $ttl, string $mode, ?User $actor = null): object
    {
        return DB::transaction(function () use ($device, $requestId, $version, $desired, $ttl, $mode, $actor) {
            Coop::whereKey($device->coop_id)->lockForUpdate()->firstOrFail();
            $locked = Device::whereKey($device->id)->lockForUpdate()->firstOrFail();
            Boundary::require($locked->coop_id === $device->coop_id && $locked->type === 'esp32', 'Light scope changed.');
            if ($actor) {
                Boundary::require($actor->fresh()->isAdmin() && $actor->fresh()->canAccessCoop($locked->coop), 'Admin revoked.');
            }
            $duplicate = DB::table('v2_deliveries')->where('message_id', $requestId)->first();
            if ($duplicate) {
                $old = json_decode($duplicate->payload, true);
                Boundary::require($duplicate->device_id === $locked->id && $duplicate->coop_id === $locked->coop_id
                    && $duplicate->kind === 'light-command' && $duplicate->requested_by === $actor?->id
                    && $old['config_version'] === $version && $old['desired_state'] === $desired && $old['mode'] === $mode
                    && Boundary::time($old['expires_at'])->timestamp - Boundary::time($old['generated_at'])->timestamp === $ttl,
                    'Request ID collision.');

                return $duplicate; // Return history; never restage or extend expiration.
            }
            $config = app(Configuration::class)->current($locked);
            $session = DB::table('v2_sessions')->where('device_id', $locked->id)->where('coop_id', $locked->coop_id)->where('current', true)->first();
            Boundary::require($config && $session && app(Monitor::class)->device($locked)['online'], 'Fresh authenticated feedback required.');
            Boundary::require(DB::table('v2_deliveries')->where('message_id', $config['message_id'])->where('boot_id', $session->boot_id)
                ->where('status', 'applied')->exists(), 'Configuration must be applied on this boot.');
            Boundary::require($config['config_version'] === $version && $config['settings']['lighting_mode'] === $mode
                && Boundary::time($config['expires_at'])->isFuture(), 'Version/mode expired or changed.');
            $previous = DB::table('v2_deliveries')->where('device_id', $locked->id)->where('kind', 'light-command')->latest('id')->first();
            if ($previous) {
                $old = json_decode($previous->payload, true);
                abort_if(Boundary::time($old['generated_at'])->timestamp >= now()->timestamp, 429, 'At most one new light request per second.');
            }
            $wire = ['schema_version' => 2, 'contract' => 'phase8_4_demo_v2', 'coop_id' => $locked->coop_id,
                'device_identifier' => $locked->device_identifier, 'kind' => 'command', 'request_id' => $requestId,
                'boot_id' => $session->boot_id, 'config_version' => $version, 'actuator' => 'light', 'mode' => $mode,
                'desired_state' => $desired, 'retained' => false, 'generated_at' => Boundary::stamp(),
                'expires_at' => now()->addSeconds($ttl)->utc()->format('Y-m-d\TH:i:s\Z')];
            if ($mode === 'manual') {
                app(Contract::class)->manualLight($wire, $config, now()->timestamp, $session->boot_id, true);
            }
            DB::table('v2_deliveries')->where('device_id', $locked->id)->where('kind', 'light-command')->where('status', 'pending')
                ->update(['status' => 'failed', 'reason' => 'superseded', 'lease_token' => null, 'lease_until' => null, 'updated_at' => now()]);
            $id = app(Configuration::class)->stage($locked, 'light-command', $wire, $actor?->id);

            return DB::table('v2_deliveries')->find($id);
        }, 3);
    }
}
