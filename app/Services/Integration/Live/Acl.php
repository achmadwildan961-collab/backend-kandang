<?php

namespace App\Services\Integration\Live;

use App\Services\Integration\V2\Boundary;

/** Exact allow-list for the dedicated Phase E broker, not an installer. */
final class Acl
{
    public static function rules(): array
    {
        $rules = [];
        foreach (['ESP32_DEVICE_A' => ['session/hello', 'ack', 'actuator/status', 'actuator/ack'],
            'ESP32_DEVICE_B' => ['session/hello']] as $device => $up) {
            $prefix = "smart-kandang/coops/1/devices/$device";
            foreach (['telemetry', 'status'] as $suffix) {
                $rules[] = ['poultry-backend', 'read', "$prefix/$suffix"];
                $rules[] = [$device, 'write', "$prefix/$suffix"];
            }
            foreach ($up as $suffix) {
                $rules[] = ['poultry-backend', 'read', "$prefix/integration/v2/signed/$suffix"];
                $rules[] = [$device, 'write', "$prefix/integration/v2/signed/$suffix"];
            }
            foreach ($device === 'ESP32_DEVICE_A' ? ['session/ready', 'config/threshold', 'actuator/set'] : ['session/ready', 'display'] as $suffix) {
                $rules[] = ['poultry-backend', 'write', "$prefix/integration/v2/signed/$suffix"];
                $rules[] = [$device, 'read', "$prefix/integration/v2/signed/$suffix"];
            }
        }

        return $rules;
    }

    public static function verify(string $file): void
    {
        $actual = [];
        $user = '';
        foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (preg_match('/\Auser ([A-Za-z0-9_-]+)\z/', $line, $m)) {
                $user = $m[1];

                continue;
            }
            Boundary::require(preg_match('/\Atopic (read|write) ([A-Za-z0-9_\/-]+)\z/', $line, $m) === 1, 'Unsupported/broad ACL rule.');
            $actual[] = [$user, $m[1], $m[2]];
        }
        $expected = self::rules();
        sort($actual);
        sort($expected);
        Boundary::require($actual === $expected, 'ACL must match exact Phase E roles.');
    }
}
