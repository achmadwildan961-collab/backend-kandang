<?php

namespace App\Services\Integration\Live;

use App\Services\Firmware\StagingMqttClient;
use App\Services\Mqtt\CommitAwareMqttClient;
use PhpMqtt\Client\ConnectionSettings;

class Factory
{
    public function publisher(): StagingMqttClient
    {
        Preflight::check();

        return new StagingMqttClient(config('integration_live.host'), config('integration_live.port'),
            config('integration_live.client_id').'-pub', StagingMqttClient::MQTT_3_1_1);
    }

    public function subscriber(): CommitAwareMqttClient
    {
        Preflight::check();

        return new CommitAwareMqttClient(config('integration_live.host'), config('integration_live.port'),
            config('integration_live.client_id').'-sub', CommitAwareMqttClient::MQTT_3_1_1);
    }

    public function settings(): ConnectionSettings
    {
        Preflight::check();

        return (new ConnectionSettings)->setUsername(config('integration_live.username'))->setPassword(config('integration_live.password'))
            ->setConnectTimeout(2)->setSocketTimeout(2)->setKeepAliveInterval(15)->setReconnectAutomatically(false);
    }
}
