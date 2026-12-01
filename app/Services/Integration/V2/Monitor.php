<?php

namespace App\Services\Integration\V2;

use App\Models\Device;
use App\Services\Integration\IntegrationPolicy;
use Illuminate\Support\Facades\DB;

class Monitor
{
    public function device(Device $device): array
    {
        $config = app(Configuration::class)->current($device);
        $session = DB::table('v2_sessions')->where('device_id', $device->id)->where('coop_id', $device->coop_id)->where('current', true)->first();
        $report = DB::table('v2_reports')->where('device_id', $device->id)->where('coop_id', $device->coop_id)->first();
        $freshFeedback = $session?->last_feedback_at && Boundary::time($session->last_feedback_at)->lte(now())
            && Boundary::time($session->last_feedback_at)->gt(now()->subSeconds(config('integration_v2.report_seconds')));
        $online = IntegrationPolicy::online($device) && $freshFeedback;
        $state = ! IntegrationPolicy::online($device) ? 'offline' : (! $session?->last_feedback_at ? 'unknown' : 'stale');
        $usable = $online && $config && Boundary::time($config['expires_at'])->isFuture() && $report
            && $report->boot_id === $session->boot_id && $report->config_version === $config['config_version']
            && Boundary::time($report->reported_at)->lte(now())
            && Boundary::time($report->reported_at)->gt(now()->subSeconds(config('integration_v2.report_seconds')));
        $reported = $usable ? json_decode($report->states, true) : array_fill_keys(['heater', 'light', 'cooling_fan', 'exhaust_fan'], null);
        $command = DB::table('v2_deliveries')->where('device_id', $device->id)->where('coop_id', $device->coop_id)
            ->where('kind', 'light-command')->latest('id')->first();
        $requested = $command ? json_decode($command->payload, true) : null;
        $requestCurrent = $command && $config && $command->config_version === $config['config_version']
            && $command->boot_id === $session?->boot_id && Boundary::time($command->expires_at)->isFuture()
            && in_array($command->status, ['pending', 'published'], true);
        $actuators = [];
        foreach (['heater' => 25, 'light' => 26, 'cooling_fan' => 27, 'exhaust_fan' => 32] as $name => $pin) {
            $actuators[$name] = ['gpio_target' => $pin, 'authority' => $name === 'light' ? 'backend_light' : 'esp32_edge',
                'requested' => $name === 'light' && $requestCurrent ? $requested['desired_state'] : null,
                'acknowledged' => null, 'acknowledgement_status' => 'unsupported_by_v2_wire',
                'gpio_reported' => $reported[$name], 'status' => $reported[$name] === null ? ($usable ? 'unknown' : $state) : 'gpio_reported',
                'physical_verified' => false];
        }

        return ['device_id' => $device->id, 'device_identifier' => $device->device_identifier,
            'online' => (bool) $online, 'last_feedback_at' => $session?->last_feedback_at,
            'config_version' => $config['config_version'] ?? null, 'configuration_expired' => $config ? Boundary::time($config['expires_at'])->lte(now()) : null,
            'actuators' => $actuators, 'last_light_request' => $requested, 'last_light_delivery_status' => $command?->status,
            'report_at' => $report?->reported_at, 'feedback_kind' => 'gpio', 'physical_commands_enabled' => false];
    }
}
