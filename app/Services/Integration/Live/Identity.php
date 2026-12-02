<?php

namespace App\Services\Integration\Live;

use App\Models\Device;
use App\Services\Integration\V2\Boundary;

/** Capability minted only after verifying a per-device MAC, never from topic alone. */
final class Identity
{
    private function __construct(private readonly int $id, private readonly int $coop,
        private readonly string $identifier, private readonly string $keyHash) {}

    public static function verify(string $topic, string $frame, bool $retained): array
    {
        Preflight::check();
        Boundary::require(! $retained && strlen($frame) > 65 && strlen($frame) <= 2048
            && preg_match('~\Asmart-kandang/coops/1/devices/([A-Za-z0-9_-]{1,100})/integration/v2/signed/(session/hello|ack|actuator/status|actuator/ack)\z~', $topic, $m) === 1,
            'Signed ingress topic/size/retain rejected.');
        $provisioned = config('integration_live.devices')[$m[1]] ?? null;
        $logical = str_replace('/v2/signed/', '/v2/', $topic);
        $raw = substr($frame, 65);
        Boundary::require($provisioned && $frame[64] === "\n"
            && hash_equals(Envelope::mac($logical, $raw, 'up', $provisioned['key']), substr($frame, 0, 64)), 'Message authentication rejected.');
        Boundary::require($provisioned['type'] === 'esp32' || $m[2] === 'session/hello', 'Outdoor feedback role rejected.');
        $device = Device::where('device_identifier', $m[1])->first();
        Boundary::require($device !== null, 'Unregistered signing identity.');
        $identity = new self($device->id, 1, $m[1], hash('sha256', $provisioned['key']));
        $identity->authorize($device);
        try {
            $wire = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \InvalidArgumentException('Invalid signed JSON.');
        }
        Boundary::require(is_array($wire), 'Invalid signed object.');

        return [$identity, $device, $logical, $wire];
    }

    public function authorize(Device $device): void
    {
        Preflight::check();
        $d = config('integration_live.devices')[$this->identifier] ?? null;
        Boundary::require($d && $device->id === $this->id && $device->coop_id === $this->coop
            && $device->device_identifier === $this->identifier && $device->type === $d['type']
            && hash_equals($this->keyHash, hash('sha256', $d['key'])), 'Signing identity revoked/scope changed.');
    }
}
