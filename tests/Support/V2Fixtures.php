<?php

namespace Tests\Support;

use App\Services\Firmware\V2\Contract;

trait V2Fixtures
{
    private function fixture(string $kind): array
    {
        return json_decode(file_get_contents(__DIR__."/../../contracts/firmware/v2/fixtures/$kind.json"), true, flags: JSON_THROW_ON_ERROR);
    }

    private function config(array $settings = [], array $envelope = []): array
    {
        $config = array_replace($this->fixture('config'), $envelope);
        $config['settings'] = array_replace($config['settings'], $settings);
        $config['payload_hash'] = Contract::hash($config);

        return $config;
    }

    private function input(float $temperature = 28, float $gas = 0, float $lux = 200): array
    {
        $time = strtotime('2026-12-01T08:00:00Z');
        $base = ['coop_id' => 1, 'device_identifier' => 'ESP32_DEVICE_A', 'recorded_at' => $time];
        $temperatures = [];
        for ($i = 1; $i <= 5; $i++) {
            $temperatures[] = $base + ['sensor_identifier' => 'indoor_dht22_'.$i, 'batch_key' => 'batch-1', 'value' => $temperature, 'unit' => 'celsius'];
        }

        return ['now' => $time, 'boot_id' => $this->fixture('light-command')['boot_id'], 'online' => true,
            'temperatures' => $temperatures,
            'simulated_nh3' => $base + ['value' => $gas, 'unit' => 'ppm', 'source' => 'simulated_nh3_ppm'],
            'light' => array_replace($base, ['device_identifier' => 'ESP32_DEVICE_B', 'value' => $lux, 'unit' => 'lux',
                'source' => 'BH1750', 'measurement_version' => 'bh1750_lux_v1'])];
    }
}
