<?php

namespace Tests;

use App\Jobs\DrainV2Integrations;
use App\Models\Coop;
use App\Models\Device;
use App\Models\User;
use App\Services\HumidityContract;
use App\Services\Integration\FakeMqttTransport;
use App\Services\Integration\MqttTransport;
use App\Services\Integration\V2\Boundary;
use App\Services\Integration\V2\Configuration;
use App\Services\Integration\V2\Dispatcher;
use App\Services\Integration\V2\Feedback;
use App\Services\Mqtt\TelemetryIngestor;
use App\Services\SensorCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

abstract class V2TestCase extends TestCase
{
    protected Coop $coop;

    protected Coop $otherCoop;

    protected Device $device;

    protected Device $outdoor;

    protected User $admin;

    protected User $user;

    protected User $outsider;

    protected FakeMqttTransport $transport;

    protected string $boot;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new \RuntimeException('V2 tests require disposable in-memory SQLite.');
        }
        // Real commit tests cannot use RefreshDatabase's wrapping transaction.
        // Discard this in-memory connection instead of rolling back guarded legacy migrations.
        $this->artisan('migrate:fresh', ['--force' => true]);
        RefreshDatabaseState::$migrated = false;
        $this->travelTo(CarbonImmutable::parse('2026-12-01T08:00:00Z'));
        config(['integration_v2.simulation' => true, 'integration_v2.notifications_enabled' => true]);
        Bus::fake([DrainV2Integrations::class]);
        $this->transport = new FakeMqttTransport;
        $this->app->instance(MqttTransport::class, $this->transport);
        $this->admin = User::factory()->admin()->create();
        $this->user = User::factory()->create();
        $this->outsider = User::factory()->create();
        $this->coop = Coop::create(['name' => 'V2 Demo']);
        $this->otherCoop = Coop::create(['name' => 'Other']);
        foreach ([$this->coop, $this->otherCoop] as $coop) {
            $coop->settings()->create(['notification_preferences' => config('monitoring.notification_preferences')]);
        }
        $this->coop->users()->attach($this->user);
        $this->device = $this->coop->devices()->create(['device_identifier' => 'ESP32_DEVICE_A', 'name' => 'Indoor', 'type' => 'esp32', 'connection_status' => 'online', 'last_seen_at' => now()]);
        $this->outdoor = $this->coop->devices()->create(['device_identifier' => 'ESP32_DEVICE_B', 'name' => 'Outdoor', 'type' => 'nodemcu_esp8266', 'connection_status' => 'online', 'last_seen_at' => now()]);
        config(['lighting.bh1750.telemetry_verified' => true, 'lighting.bh1750.device_identifiers' => [$this->outdoor->device_identifier]]);
        config(['mqtt.device_sensors' => [$this->device->device_identifier => [...SensorCatalog::indoorIdentifiers(), ...HumidityContract::indoorIdentifiers(), 'gas_adc'],
            $this->outdoor->device_identifier => ['outdoor_temperature', 'outdoor_humidity', 'outdoor_light_lux']]]);
        $this->boot = (string) Str::uuid();
        app(Feedback::class)->openSession($this->device, $this->boot);
    }

    protected function settingsV2(array $overrides = []): array
    {
        return array_replace(json_decode(file_get_contents(base_path('contracts/firmware/v2/fixtures/config.json')), true)['settings'], $overrides);
    }

    protected function stage(array $settings = [], int $expected = 0, int $ttl = 3600): object
    {
        $result = app(Configuration::class)->save($this->coop, $this->device, $this->settingsV2($settings), $expected, $ttl, $this->admin);

        return DB::table('v2_deliveries')->find($result['delivery_id']);
    }

    protected function wire(string $kind = 'ack', int $sequence = 1, array $overrides = []): array
    {
        $config = app(Configuration::class)->current($this->device);
        $common = ['schema_version' => 2, 'contract' => 'phase8_4_demo_v2', 'coop_id' => $this->coop->id,
            'device_identifier' => $this->device->device_identifier, 'kind' => $kind, 'message_id' => (string) Str::uuid(),
            'boot_id' => $this->boot, 'sequence' => $sequence, 'sent_at' => Boundary::stamp(), 'config_version' => $config['config_version']];
        $extra = $kind === 'ack' ? ['configuration_message_id' => $config['message_id'], 'payload_hash' => $config['payload_hash'], 'status' => 'applied']
            : ['feedback_kind' => 'gpio', 'states' => ['heater' => null, 'light' => null, 'cooling_fan' => null, 'exhaust_fan' => null]];

        return array_replace($common + $extra, $overrides);
    }

    protected function feedback(array $wire, bool $retained = false): string
    {
        return app(Feedback::class)->ingest($this->device, Boundary::topic($this->device, $wire['kind']), $wire, $retained);
    }

    protected function applied(array $settings = []): object
    {
        $row = $this->stage($settings);
        $this->assertSame('published', app(Dispatcher::class)->dispatch($row->id));
        $this->assertSame('accepted', $this->feedback($this->wire()));

        return $row;
    }

    protected function reject(callable $action): void
    {
        try {
            $action();
            $this->fail('Invalid operation was accepted.');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    protected function uri(string $path): string
    {
        return "/api/v1/coops/{$this->coop->id}/integration/v2/$path";
    }

    protected function asUser(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('test')->plainTextToken);
    }

    protected function batch(float $temp = 28, float $humidity = 60, ?array $values = null, ?Device $device = null): void
    {
        $device ??= $this->device;
        $values ??= array_fill_keys(SensorCatalog::indoorIdentifiers(), $temp) + array_fill_keys(HumidityContract::indoorIdentifiers(), $humidity) + ['gas_adc' => 4095];
        $wire = ['message_id' => (string) Str::uuid(), 'sent_at' => now()->format('Y-m-d\TH:i:s.u\Z'),
            'readings' => array_map(fn ($id, $v) => ['sensor_identifier' => $id, 'value' => $v], array_keys($values), array_values($values))];
        $this->assertSame('accepted', app(TelemetryIngestor::class)->ingest("smart-kandang/coops/{$this->coop->id}/devices/{$device->device_identifier}/telemetry", json_encode($wire)));
    }
}
