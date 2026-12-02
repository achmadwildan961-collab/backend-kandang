<?php

namespace App\Services\Integration\Live;

use App\Services\Integration\V2\Boundary;
use Illuminate\Support\Facades\DB;

final class Preflight
{
    public static function check(): void
    {
        $c = config('integration_live');
        Boundary::require(is_array($c) && $c['v2_enabled'] === true && $c['v21_enabled'] === true
            && $c['acceptance'] === 'phase_e_isolated_staging' && $c['physical_outputs'] === false
            && app()->environment(['testing', 'staging']) && $c['host'] === '127.0.0.1'
            && is_int($c['port']) && $c['port'] >= 18884 && $c['port'] <= 18889,
            'Live staging preflight rejected.');
        $db = DB::connection();
        Boundary::require(($db->getDriverName() === 'sqlite' && $db->getDatabaseName() === ':memory:')
            || ($db->getDriverName() === 'mysql' && $db->getDatabaseName() === 'smart_kandang_test'
                && $db->getConfig('host') === '127.0.0.1'), 'Isolated staging database required.');
        Boundary::require(is_string($c['username']) && $c['username'] !== '' && is_string($c['password']) && $c['password'] !== ''
            && preg_match('/\A[a-zA-Z0-9_-]{1,80}\z/', $c['client_id']) === 1, 'Staging credentials/client required.');
        Boundary::require(is_string($c['acl_file']) && is_file($c['acl_file']) && is_string($c['acl_sha256'])
            && hash_equals(hash_file('sha256', $c['acl_file']), $c['acl_sha256']), 'Reviewed ACL file/hash required.');
        Acl::verify($c['acl_file']);
        Boundary::require($c['username'] === 'poultry-backend', 'Dedicated backend account required.');
        Boundary::require(is_array($c['devices']) && count($c['devices']) > 0, 'Provisioned signing identities required.');
        $keys = [];
        foreach ($c['devices'] as $id => $d) {
            Boundary::require(in_array($id, ['ESP32_DEVICE_A', 'ESP32_DEVICE_B'], true)
                && ($d['type'] ?? null) === ($id === 'ESP32_DEVICE_A' ? 'esp32' : 'nodemcu_esp8266'), 'Phase E device role mismatch.');
            Boundary::require(preg_match('/\A[A-Za-z0-9_-]{1,100}\z/', $id) === 1 && ($d['coop_id'] ?? null) === 1
                && in_array($d['type'] ?? null, ['esp32', 'nodemcu_esp8266'], true)
                && is_string($d['key'] ?? null) && preg_match('/\A[0-9a-f]{64}\z/', $d['key']) === 1
                && ! in_array($d['key'], $keys, true), 'Invalid/shared signing identity.');
            $keys[] = $d['key'];
        }
    }

    public static function enabled(): bool
    {
        if (config('integration_live.v2_enabled') !== true || config('integration_live.v21_enabled') !== true) {
            return false;
        }
        try {
            self::check();

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
