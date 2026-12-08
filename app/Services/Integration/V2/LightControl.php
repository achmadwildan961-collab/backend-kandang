<?php

namespace App\Services\Integration\V2;

use App\Models\Coop;
use App\Models\Device;
use App\Models\User;
use App\Services\Calibration\BenchConfiguration;
use App\Services\Integration\IntegrationPolicy;
use App\Services\Integration\Live\Channel;
use App\Services\Integration\LocalLighting\Policy;
use App\Services\Integration\LocalLighting\Projection;
use Illuminate\Support\Facades\DB;

/** REST projection over the existing V2 outbox. Never enables physical transport. */
class LightControl
{
    public function snapshot(Coop $coop, ?Device $device): array
    {
        if ($device && Policy::owns($device)) {
            return app(Projection::class)->snapshot($device);
        }
        $config = $device ? app(Configuration::class)->current($device) : null;
        $monitor = $device ? app(Monitor::class)->device($device) : null;
        $session = $device ? DB::table('v2_sessions')->where('coop_id', $coop->id)->where('device_id', $device->id)->where('current', true)->first() : null;
        $delivery = $config ? DB::table('v2_deliveries')->where('coop_id', $coop->id)->where('device_id', $device->id)
            ->where('message_id', $config['message_id'])->where('kind', 'config')->first() : null;
        $applied = $delivery && $delivery->status === 'applied' && $delivery->boot_id === $session?->boot_id
            && $monitor['online'] && Boundary::time($config['expires_at'])->isFuture();
        $reason = ! $device ? 'indoor_device_missing_or_ambiguous'
            : (! Channel::enabled() ? 'physical_contract_unapproved'
                : (app(BenchConfiguration::class)->enabled($coop) ? 'bench_policy_firmware_unsupported'
                    : (! $monitor['online'] ? 'device_offline_or_feedback_missing'
                        : ($session?->protocol !== 'v2.1' ? 'authenticated_v21_session_required'
                            : (! $config || ! Boundary::time($config['expires_at'])->isFuture() ? 'configuration_missing_or_expired' : null)))));
        $available = $reason === null;
        $command = $device ? DB::table('v2_deliveries')->where('coop_id', $coop->id)->where('device_id', $device->id)
            ->where('kind', 'light-command')->latest('id')->first() : null;
        $intent = $command ? json_decode($command->payload, true) : null;
        $ack = $command ? DB::table('v21_command_acks')->where('coop_id', $coop->id)->where('device_id', $device->id)
            ->where('request_id', $command->message_id)->where('boot_id', $command->boot_id)->first() : null;
        $state = ! $command ? 'unknown' : ($ack?->status === 'rejected' ? 'rejected'
            : (in_array($command->status, ['failed', 'blocked'], true) ? ($command->status === 'blocked' ? 'rejected' : 'failed')
                : (Boundary::time($command->expires_at)->lte(now()) ? 'expired'
                    : ($command->boot_id !== $session?->boot_id || $command->config_version !== ($config['config_version'] ?? null) ? 'failed'
                        : ($ack ? 'acknowledged' : ($command->status === 'pending' ? 'queued' : $command->status))))));
        $until = now()->addSeconds(10);
        foreach ([$config['expires_at'] ?? null, $session?->enrolled_until,
            $session?->last_feedback_at ? Boundary::time($session->last_feedback_at)->addSeconds(config('integration_v2.report_seconds')) : null] as $expiry) {
            if ($expiry) {
                $until = $until->min(Boundary::time($expiry));
            }
        }

        return ['contract' => 'poultriq_lighting_control_v1', 'coop_id' => $coop->id,
            'device_identifier' => $device?->device_identifier, 'as_of' => Boundary::stamp(), 'valid_until' => $until->toISOString(),
            'capabilities' => ['mode_selection' => $available, 'manual_commands' => $available && $applied && $config['settings']['lighting_mode'] === 'manual',
                'manual_physical_control' => false, 'local_auto_resume_supported' => false,
                'control_scope' => $available ? 'isolated_staging' : 'unavailable'],
            'unavailable_reason' => $reason, 'telemetry_online' => $device && IntegrationPolicy::online($device),
            'online' => (bool) ($monitor['online'] ?? false), 'authority' => 'backend_light',
            'requested_mode' => $config['settings']['lighting_mode'] ?? null,
            'applied_mode' => $applied ? $config['settings']['lighting_mode'] : null,
            'configuration' => ['version' => $config['config_version'] ?? null, 'status' => $delivery?->status ?? 'unknown', 'applied' => (bool) $applied],
            'command' => $command ? ['request_id' => $command->message_id, 'requested' => $intent['desired_state'],
                'status' => $state, 'reason' => $ack?->reason ?? $command->reason,
                'expires_at' => Boundary::time($command->expires_at)->toISOString(),
                'acknowledged' => $monitor['actuators']['light']['acknowledged'],
                'acknowledged_at' => $ack?->sent_at ? Boundary::time($ack->sent_at)->toISOString() : null] : null,
            'gpio_reported' => $monitor['actuators']['light']['gpio_reported'] ?? null,
            'reported_at' => $monitor && $monitor['actuators']['light']['gpio_reported'] !== null ? Boundary::time($monitor['report_at'])->toISOString() : null,
            'physical_verified' => false];
    }

    public function mode(Coop $coop, Device $device, User $actor, string $mode, int $expected): array
    {
        abort_if(Policy::owns($device), 409, 'Explicit local protocol and lighting revision required.');

        return DB::transaction(function () use ($coop, $device, $actor, $mode, $expected) {
            Coop::whereKey($coop->id)->lockForUpdate()->firstOrFail();
            $device = Device::whereKey($device->id)->where('coop_id', $coop->id)->where('type', 'esp32')->lockForUpdate()->firstOrFail();
            abort_unless($actor->fresh()->isAdmin() && $actor->fresh()->canAccessCoop($coop), 403);
            $status = $this->snapshot($coop, $device);
            abort_unless($status['capabilities']['mode_selection'], 409, $status['unavailable_reason']);
            $config = app(Configuration::class)->current($device);
            abort_unless($config['config_version'] === $expected, 409, 'V2 configuration version conflict.');
            if ($config['settings']['lighting_mode'] !== $mode) {
                $settings = $config['settings'];
                $settings['lighting_mode'] = $mode; // Never copy thermal/gas defaults from a client.
                $ttl = min(3600, Boundary::time($config['expires_at'])->timestamp - now()->timestamp);
                abort_unless($ttl > 0, 409, 'Configuration expired.');
                app(Configuration::class)->save($coop, $device, $settings, $expected, $ttl, $actor);
            }

            return $this->snapshot($coop, $device);
        }, 3);
    }
}
