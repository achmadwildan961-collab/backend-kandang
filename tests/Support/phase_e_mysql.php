<?php

use App\Models\Coop;
use App\Models\User;
use App\Services\Firmware\StagingMqttClient;
use App\Services\Integration\CanonicalPayload;
use App\Services\Integration\Live\Envelope;
use App\Services\Integration\Live\Factory;
use App\Services\Integration\Live\Receiver;
use App\Services\Integration\V2\Boundary;
use App\Services\Integration\V2\Configuration;
use App\Services\Integration\V2\Dispatcher;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Explicit local smoke only: PHASE_E_MYSQL_TEST=1 php tests/Support/phase_e_mysql.php
// Checks server datadir BEFORE creating or migrating any schema. No project DB fallback.
if (getenv('PHASE_E_MYSQL_TEST') !== '1') {
    exit("Isolated MySQL smoke not requested.\n");
}
$root = dirname(__DIR__, 2);
$expected = realpath(getenv('PHASE_E_MYSQL_DATADIR') ?: $root.'/.runtime/phase8-4-e/mysql/data');
if (! $expected) {
    throw new RuntimeException('Create the disposable server first.');
}
$pdo = new PDO('mysql:host=127.0.0.1;port=33387;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$normalize = fn ($s) => strtolower(rtrim(str_replace('\\', '/', $s), '/'));
if (! str_starts_with($normalize($expected), $normalize(realpath($root.'/.runtime')).'/')) {
    throw new RuntimeException('Disposable datadir must be inside workspace .runtime.');
}
if ($normalize($pdo->query('SELECT @@datadir')->fetchColumn()) !== $normalize($expected)) {
    throw new RuntimeException('Refusing non-disposable MySQL server.');
}
$pdo->exec('CREATE DATABASE IF NOT EXISTS smart_kandang_test');
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '33387',
    'DB_DATABASE' => 'smart_kandang_test', 'DB_USERNAME' => 'root', 'DB_PASSWORD' => '', 'DB_URL' => '',
    'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'SESSION_DRIVER' => 'array'] as $k => $v) {
    putenv("$k=$v");
    $_ENV[$k] = $_SERVER[$k] = $v;
}
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$check = function (bool $ok, string $name) {
    if (! $ok) {
        throw new RuntimeException($name);
    }
};
$check(Artisan::call('migrate', ['--force' => true]) === 0, 'Migration failed');
$check(DB::table('devices')->count() === 0, 'Smoke requires fresh disposable schema');
$coop = Coop::create(['name' => 'Phase E disposable MySQL']);
$coop->settings()->create(['notification_preferences' => config('monitoring.notification_preferences')]);
$admin = User::factory()->admin()->create();
$device = $coop->devices()->create(['device_identifier' => 'ESP32_DEVICE_A', 'name' => 'Indoor', 'type' => 'esp32', 'connection_status' => 'online', 'last_seen_at' => now()]);
$acl = $root.'/docs/deployment/phase-e/mosquitto.acl.example';
config(['integration_live.v2_enabled' => true, 'integration_live.v21_enabled' => true,
    'integration_live.acceptance' => 'phase_e_isolated_staging', 'integration_live.username' => 'poultry-backend',
    'integration_live.password' => 'test-only', 'integration_live.acl_file' => $acl,
    'integration_live.acl_sha256' => hash_file('sha256', $acl),
    'integration_live.devices' => ['ESP32_DEVICE_A' => ['coop_id' => 1, 'type' => 'esp32', 'key' => str_repeat('a', 64)]]]);
$sent = [];
$client = Mockery::mock(StagingMqttClient::class);
$client->shouldReceive('connect');
$client->shouldReceive('loop');
$client->shouldReceive('disconnect');
$client->shouldReceive('isConnected')->andReturn(true);
$client->shouldReceive('brokerAcknowledged')->andReturn(true);
$client->shouldReceive('publish')->andReturnUsing(function ($t, $p, $q, $r) use (&$sent) {
    $sent[] = [$t, $p, $q, $r];
});
$factory = Mockery::mock(Factory::class)->makePartial();
$factory->shouldReceive('publisher')->andReturn($client);
$app->instance(Factory::class, $factory);
$boot = (string) Str::uuid();
$hello = ['schema_version' => 2, 'contract' => 'phase8_4_demo_v2_1', 'kind' => 'session_hello', 'coop_id' => 1,
    'device_identifier' => $device->device_identifier, 'boot_id' => $boot, 'message_id' => (string) Str::uuid(), 'sequence' => 1,
    'sent_at' => Boundary::stamp(), 'expires_at' => now()->addSeconds(30)->utc()->format('Y-m-d\TH:i:s\Z')];
$send = function ($wire, $suffix) {
    $topic = 'smart-kandang/coops/1/devices/ESP32_DEVICE_A/integration/v2/'.$suffix;

    return app(Receiver::class)->receive(str_replace('/v2/', '/v2/signed/', $topic), Envelope::frame($topic, CanonicalPayload::encode($wire), 'up', str_repeat('a', 64)), false);
};
DB::beginTransaction();
$send($hello, 'session/hello');
$check($sent === [], 'Published before outer commit');
DB::rollBack();
$check(DB::table('v21_session_replies')->count() === 0, 'Rollback failed');
$check($send($hello, 'session/hello') === 'accepted' && count($sent) === 1, 'Enrollment failed');
$settings = json_decode(file_get_contents($root.'/contracts/firmware/v2/fixtures/config.json'), true)['settings'];
$config = app(Configuration::class)->save($coop, $device, $settings, 0, 3600, $admin);
$check(app(Dispatcher::class)->dispatch($config['delivery_id']) === 'published', 'Config delivery failed');
$wire = $config['configuration'];
$ack = ['schema_version' => 2, 'contract' => 'phase8_4_demo_v2', 'kind' => 'ack', 'coop_id' => 1,
    'device_identifier' => $device->device_identifier, 'boot_id' => $boot, 'message_id' => (string) Str::uuid(), 'sequence' => 2,
    'sent_at' => Boundary::stamp(), 'config_version' => 1, 'configuration_message_id' => $wire['message_id'], 'payload_hash' => $wire['payload_hash'], 'status' => 'applied'];
$check($send($ack, 'ack') === 'accepted' && $send($ack, 'ack') === 'duplicate', 'ACK/dedup failed');
$check(DB::table('v2_deliveries')->value('status') === 'applied', 'NVS config ACK not stored');
$check(DB::table('v2_reports')->count() === 0, 'ACK fabricated GPIO report');
$migration = require $root.'/database/migrations/2026_12_02_000001_add_signed_staging_delivery_channels.php';
$migration->down();
$check(DB::table('v2_configurations')->count() === 1, 'Rollback damaged existing V2 data');
$migration->up();
Mockery::close();
echo "PASS disposable MySQL: migration, rollback, signed enrollment, config, ACK/dedup, outer transaction and no GPIO. Broker MOCK.\n";
