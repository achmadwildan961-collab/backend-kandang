<?php

namespace App\Services\Integration\LocalLighting;

use App\Models\Device;
use App\Services\Firmware\ContractTime;
use App\Services\Integration\Live\Channel;
use Illuminate\Support\Facades\DB;

final class Policy
{
    public static function owns(Device $device): bool
    {
        // Remains reserved after approval expires/revocation; never fall back to demo configuration.
        return array_key_exists($device->device_identifier, config('local_lighting.devices', []))
            || DB::table('local_lighting_states')->where('device_id', $device->id)->exists();
    }

    public static function approved(Device $device): bool
    {
        $d = config('local_lighting.devices', [])[$device->device_identifier] ?? [];
        try {
            return config('local_lighting.enabled') === true && Channel::enabled() && $device->type === 'esp32'
                && ($d['coop_id'] ?? null) === $device->coop_id && ($d['contract'] ?? null) === Contract::MARKER
                && is_string($d['firmware_sha256'] ?? null) && preg_match('/\A[0-9a-f]{64}\z/', $d['firmware_sha256']) === 1
                && is_string($d['review_reference'] ?? null) && trim($d['review_reference']) !== ''
                && isset($d['expires_at']) && ContractTime::parse($d['expires_at'])->isFuture();
        } catch (\Throwable) {
            return false;
        }
    }

    public static function physical(Device $device): bool
    {
        // No approved physical transport/acceptance provider exists. A config flag alone cannot unlock it.
        // A separate reviewed activation implementation must bind evidence, build, boot and transport.
        return false;
    }
}
