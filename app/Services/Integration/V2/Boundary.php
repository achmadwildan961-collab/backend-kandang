<?php

namespace App\Services\Integration\V2;

use App\Models\Device;
use App\Services\Firmware\StagingIdentity;
use App\Services\Integration\FakeMqttTransport;
use App\Services\Integration\IntegrationPolicy;
use App\Services\Integration\Live\Identity;
use App\Services\Integration\MqttTransport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class Boundary
{
    public static function simulation(): bool
    {
        return app()->runningUnitTests() && config('integration_v2.simulation') === true
            && DB::connection()->getDriverName() === 'sqlite' && DB::connection()->getDatabaseName() === ':memory:';
    }

    public static function canPublish(): bool
    {
        return self::simulation() && app(MqttTransport::class) instanceof FakeMqttTransport;
    }

    public static function authenticate(Device $device, StagingIdentity|Identity|null $identity): void
    {
        self::require(IntegrationPolicy::target($device), 'Unsupported device.');
        if ($identity) {
            $identity->authorize($device);
        } else {
            self::require(self::simulation(), 'V2 requires authenticated staging identity.');
        }
    }

    public static function topic(Device $device, string $kind): string
    {
        $suffix = ['config' => 'config/threshold', 'light-command' => 'actuator/set',
            'lighting-mode' => 'actuator/set', 'lighting-command' => 'actuator/set', 'lighting-ack' => 'actuator/ack',
            'report' => 'actuator/status', 'ack' => 'ack', 'display' => 'display'][$kind];

        return "smart-kandang/coops/{$device->coop_id}/devices/{$device->device_identifier}/integration/v2/$suffix";
    }

    public static function time($value): CarbonImmutable
    {
        return CarbonImmutable::parse($value, 'UTC');
    }

    public static function stamp(): string
    {
        return now()->utc()->format('Y-m-d\TH:i:s\Z');
    }

    public static function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new InvalidArgumentException($message);
        }
    }
}
