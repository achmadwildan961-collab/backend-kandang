<?php

namespace App\Services\Integration\V2;

use App\Models\Coop;
use App\Models\Device;
use App\Models\User;
use App\Services\Calibration\BenchConfiguration;
use App\Services\Firmware\V2\Contract;
use App\Services\Integration\CanonicalPayload;
use App\Services\Integration\IntegrationPolicy;
use App\Services\Integration\Live\Channel;
use App\Services\Integration\LocalLighting\Control;
use App\Services\Integration\LocalLighting\Policy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Dispatcher
{
    public function run(int $limit = 100): void
    {
        if (! Channel::enabled()) {
            return;
        }
        $due = DB::table('v2_deliveries')->where('transport_channel', Channel::name())->where(fn ($q) => $q->where('status', 'pending')
            ->orWhere(fn ($c) => $c->where('kind', 'config')->whereIn('status', ['published', 'acknowledged'])))
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now())->orWhere('expires_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('lease_until')->orWhere('lease_until', '<=', now()));
        foreach ($due->orderBy('id')->limit(max(1, min(100, $limit)))->pluck('id') as $id) {
            $this->dispatch($id);
        }
    }

    public function dispatch(int $id): string
    {
        if (! Channel::enabled()) {
            return 'blocked';
        }
        // Never publish a snapshot visible only inside an uncommitted transaction.
        if (DB::transactionLevel() !== 0) {
            return 'uncommitted';
        }
        $candidate = DB::table('v2_deliveries')->find($id);
        if (! $candidate || $candidate->transport_channel !== Channel::name()) {
            return 'skipped';
        }
        $claim = DB::transaction(function () use ($candidate, $id) {
            Coop::whereKey($candidate->coop_id)->lockForUpdate()->firstOrFail();
            $device = Device::whereKey($candidate->device_id)->lockForUpdate()->firstOrFail();
            $row = DB::table('v2_deliveries')->where('id', $id)->lockForUpdate()->first();
            if (in_array($row->kind, ['lighting-mode', 'lighting-command'], true)
                && in_array($row->status, ['pending', 'published', 'acknowledged'], true)
                && Boundary::time($row->expires_at)->lte(now())) {
                return $this->finish($id, 'expired', 'expired');
            }
            if (! in_array($row->status, ['pending', 'published', 'acknowledged'], true)
                || ($row->kind !== 'config' && in_array($row->status, ['published', 'acknowledged'], true))) {
                return 'skipped';
            }
            if (Boundary::time($row->expires_at)->lte(now())) {
                return $this->finish($id, 'expired', 'expired');
            }
            if ($row->lease_until && Boundary::time($row->lease_until)->isFuture()) {
                return 'skipped';
            }
            if ($row->kind === 'light-command' && app(BenchConfiguration::class)->enabled($device->coop)) {
                return $this->finish($id, 'blocked', 'bench_policy_firmware_unsupported');
            }
            try {
                $wire = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
                Boundary::require(is_array($wire), 'Malformed outbox payload.');
                $this->validateCurrent($row, $device, $wire);
            } catch (\InvalidArgumentException|\JsonException $e) {
                return $this->finish($id, 'failed', 'invalid_or_superseded');
            }
            if ($row->next_attempt_at && Boundary::time($row->next_attempt_at)->isFuture()) {
                return 'skipped';
            }
            if ($row->attempts >= config('integration_v2.max_attempts')) {
                return $this->finish($id, 'failed', $row->published_at ? 'ack_timeout' : 'transport_failed');
            }
            $session = DB::table('v2_sessions')->where('device_id', $device->id)->where('coop_id', $device->coop_id)->where('current', true)->first();
            if (Channel::name() === 'signed_staging' && (! $session || $session->protocol !== 'v2.1')) {
                DB::table('v2_deliveries')->where('id', $id)->update(['next_attempt_at' => now()->addSeconds(config('integration_v2.retry_seconds'))]);

                return 'session_unavailable';
            }
            if ($session && $session->protocol === 'v2.1' && (! $session->enrolled_until || Boundary::time($session->enrolled_until)->lte(now()))) {
                DB::table('v2_deliveries')->where('id', $id)->update(['next_attempt_at' => now()->addSeconds(config('integration_v2.retry_seconds'))]);

                return 'session_expired';
            }
            // Session authentication is not a heartbeat. Config may bootstrap ACK, but
            // commands need a recent, validated report/ACK as well as legacy telemetry.
            if (! IntegrationPolicy::online($device) || ($row->kind !== 'display' && ! $session)) {
                DB::table('v2_deliveries')->where('id', $id)->update(['next_attempt_at' => now()->addSeconds(config('integration_v2.retry_seconds'))]);

                return 'offline';
            }
            if ($row->kind === 'light-command' && (! $session->last_feedback_at
                || Boundary::time($session->last_feedback_at)->lte(now()->subSeconds(config('integration_v2.report_seconds')))
                || $row->boot_id !== $session->boot_id)) {
                return $this->finish($id, 'failed', 'session_unavailable');
            }
            $token = (string) Str::uuid();
            DB::table('v2_deliveries')->where('id', $id)->update(['attempts' => $row->attempts + 1,
                'boot_id' => $row->kind === 'config' ? $session->boot_id : $row->boot_id,
                'lease_token' => $token, 'lease_until' => now()->addSeconds(config('integration_v2.lease_seconds')), 'updated_at' => now()]);

            return [$device, $row, $wire, $token];
        }, 3);
        if (is_string($claim)) {
            return $claim;
        }
        [$device, $row, $wire, $token] = $claim;
        try {
            Channel::publish(Boundary::topic($device, $row->kind), $wire, $row->kind === 'config', $row->message_id);
            $changed = DB::table('v2_deliveries')->where('id', $id)->where('lease_token', $token)
                ->update(['status' => $row->status === 'acknowledged' ? 'acknowledged' : 'published', 'published_at' => $row->published_at ?? now(), 'reason' => null, 'lease_token' => null, 'lease_until' => null,
                    'next_attempt_at' => now()->addSeconds(config('integration_v2.ack_seconds')), 'updated_at' => now()]);

            return $changed ? 'published' : 'feedback_received';
        } catch (\Throwable $e) {
            DB::table('v2_deliveries')->where('id', $id)->where('lease_token', $token)
                ->update(['reason' => 'transport_retry', 'lease_token' => null, 'lease_until' => null,
                    'next_attempt_at' => now()->addSeconds(config('integration_v2.retry_seconds')), 'updated_at' => now()]);

            return 'retry';
        }
    }

    public function validateCurrent(object $row, Device $device, array $wire): void
    {
        if (in_array($row->kind, ['lighting-mode', 'lighting-command'], true)) {
            app(Control::class)->validateDelivery($row, $device, $wire);

            return;
        }
        Boundary::require(! in_array($row->kind, ['config', 'light-command'], true)
            || ! Policy::owns($device), 'Local AUTO authority excludes legacy demo delivery.');
        Boundary::require($row->kind !== 'light-command' || ! app(BenchConfiguration::class)->enabled($device->coop),
            'Bench policy cannot publish the legacy light command.');
        app(Contract::class)->validate($row->kind, $wire);
        Boundary::require($row->coop_id === $device->coop_id && IntegrationPolicy::target($device)
            && $wire['coop_id'] === $device->coop_id && $wire['device_identifier'] === $device->device_identifier
            && hash_equals($row->payload_hash, hash('sha256', CanonicalPayload::encode($wire))), 'Outbox integrity mismatch.');
        Boundary::require(Boundary::time($wire['generated_at'])->lte(now()) && Boundary::time($wire['expires_at'])->isFuture(), 'Expired snapshot.');
        if ($row->kind === 'display') {
            Boundary::require($device->type === 'nodemcu_esp8266', 'Outdoor display required.');

            return;
        }
        $current = app(Configuration::class)->current($device);
        Boundary::require($device->type === 'esp32' && $current !== null && $current['config_version'] === $row->config_version
            && Boundary::time($current['expires_at'])->isFuture(), 'Config is no longer current.');
        if ($row->kind === 'config') {
            Boundary::require(hash_equals($current['payload_hash'], $wire['payload_hash']), 'Snapshot hash changed.');
        } else {
            Boundary::require($wire['mode'] === $current['settings']['lighting_mode'], 'Light mode mismatch.');
            if ($wire['mode'] === 'manual') {
                $actor = User::find($row->requested_by);
                Boundary::require($actor && $actor->isAdmin() && $actor->canAccessCoop($device->coop), 'Command authority revoked.');
            }
        }
    }

    private function finish(int $id, string $state, string $reason): string
    {
        DB::table('v2_deliveries')->where('id', $id)->update(['status' => $state, 'reason' => $reason,
            'lease_token' => null, 'lease_until' => null, 'updated_at' => now()]);

        return $state;
    }
}
