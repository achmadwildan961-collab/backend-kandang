<?php

namespace App\Services\Integration\LocalLighting;

use App\Models\Device;
use App\Services\Integration\IntegrationPolicy;
use App\Services\Integration\V2\Boundary;
use Illuminate\Support\Facades\DB;

class Projection
{
    public function snapshot(Device $device): array
    {
        $c = app(Control::class);
        $s = $c->state($device);
        $r = $c->report($device);
        $ready = Policy::approved($device) && $r !== null;
        $mode = $s?->mode_request_id ? DB::table('v2_deliveries')->where('message_id', $s->mode_request_id)->first() : null;
        $row = DB::table('v2_deliveries')->where('device_id', $device->id)->where('coop_id', $device->coop_id)->where('kind', 'lighting-command')->latest('id')->first();
        $intent = $row ? json_decode($row->payload, true) : null;
        $ack = $row ? DB::table('local_lighting_acks')->where('request_id', $row->message_id)->first() : null;
        $ackWire = $ack ? json_decode($ack->payload, true) : null;
        $current = $r && $s && $r['lighting_revision'] === $s->lighting_revision;
        $until = now()->addSeconds(10);
        foreach ([$c->session($device)?->enrolled_until, $r['expires_at'] ?? null,
            config('local_lighting.devices', [])[$device->device_identifier]['expires_at'] ?? null,
            $s?->lease_expires_at] as $end) {
            if ($end && Boundary::time($end)->isFuture()) {
                $until = $until->min(Boundary::time($end));
            }
        }
        $status = $row ? $this->status($row, $s, $c->session($device)) : 'unknown';

        return ['contract' => 'poultriq_lighting_control_v1', 'coop_id' => $device->coop_id, 'device_identifier' => $device->device_identifier,
            'as_of' => Boundary::stamp(), 'valid_until' => $until->toISOString(),
            'protocol' => Contract::MARKER, 'version_domain' => 'lighting_revision', 'lighting_revision' => $s?->lighting_revision,
            'capabilities' => ['mode_selection' => $ready, 'manual_commands' => $ready && $s && $c->manualReady($device, $s),
                'manual_physical_control' => Policy::physical($device), 'local_auto_resume_supported' => Policy::physical($device),
                'control_scope' => $ready ? 'isolated_staging' : 'unavailable'],
            'unavailable_reason' => ! Policy::approved($device) ? 'local_lighting_unapproved' : (! $r ? 'local_lighting_report_unavailable' : null),
            'telemetry_online' => IntegrationPolicy::online($device), 'online' => $r !== null,
            'authority' => $current ? $r['authority'] : 'unknown', 'requested_mode' => $s?->requested_mode,
            'applied_mode' => $current ? $r['mode'] : null,
            // Never reinterpret the existing thermal/demo config version for an old client.
            'configuration' => ['version' => null, 'status' => 'not_applicable', 'applied' => false],
            'mode_request' => $mode ? ['request_id' => $mode->message_id, 'status' => $this->status($mode, $s, $c->session($device)), 'reason' => $mode->reason] : null,
            'lease_expires_at' => $s?->lease_expires_at ? Boundary::time($s->lease_expires_at)->toISOString() : null,
            'command' => $row ? ['request_id' => $row->message_id, 'requested' => $intent['desired_state'], 'status' => $status,
                'reason' => $ackWire['reason'] ?? $row->reason, 'expires_at' => Boundary::time($row->expires_at)->toISOString(),
                'acknowledged' => $ready && $status === 'acknowledged' ? $intent['desired_state'] : null,
                'acknowledged_at' => $ackWire['sent_at'] ?? null] : null,
            'gpio_reported' => $current ? $r['gpio_state'] : null, 'reported_at' => $current && $r['gpio_state'] !== null ? $r['sent_at'] : null,
            'physical_verified' => false];
    }

    private function status(object $row, ?object $state, ?object $session): string
    {
        if (in_array($row->status, ['failed', 'blocked'], true)) {
            $ack = DB::table('local_lighting_acks')->where('request_id', $row->message_id)->first();

            return $ack && json_decode($ack->payload, true)['status'] === 'rejected' ? 'rejected' : $row->status;
        }
        if (Boundary::time($row->expires_at)->lte(now())) {
            return 'expired';
        }
        $wire = json_decode($row->payload, true);
        if ($row->boot_id !== $session?->boot_id || $wire['lighting_revision'] !== $state?->lighting_revision) {
            return 'failed';
        }

        return $row->status === 'pending' ? 'queued' : $row->status;
    }
}
