<?php

namespace App\Services\Integration\Live;

use App\Models\Coop;
use App\Models\Device;
use App\Services\Integration\V2\Boundary;
use App\Services\Integration\V21\Ingress;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReadyDelivery
{
    public function dispatch(int $id): string
    {
        if (! Preflight::enabled() || DB::transactionLevel() !== 0) {
            return 'blocked';
        }
        $candidate = DB::table('v21_session_replies')->find($id);
        if (! $candidate) {
            return 'skipped';
        }
        $claim = DB::transaction(function () use ($candidate, $id) {
            Coop::whereKey($candidate->coop_id)->lockForUpdate()->firstOrFail();
            $device = Device::whereKey($candidate->device_id)->lockForUpdate()->firstOrFail();
            $row = DB::table('v21_session_replies')->where('id', $id)->lockForUpdate()->first();
            if ($row->transport_channel !== 'signed_staging' || ! in_array($row->status, ['pending', 'published'], true)) {
                return 'skipped';
            }
            if (Boundary::time($row->hello_sent_at)->lte(now()->subSeconds(30)) || Boundary::time($row->expires_at)->lte(now())) {
                DB::table('v21_session_replies')->where('id', $id)->update(['status' => 'expired', 'reason' => 'challenge_expired']);

                return 'expired';
            }
            if (($row->lease_until && Boundary::time($row->lease_until)->isFuture())
                || ($row->next_attempt_at && Boundary::time($row->next_attempt_at)->isFuture())) {
                return 'skipped';
            }
            if ($row->attempts >= 3) {
                DB::table('v21_session_replies')->where('id', $id)->update(['status' => 'failed', 'reason' => 'transport_failed']);

                return 'failed';
            }
            $token = (string) Str::uuid();
            DB::table('v21_session_replies')->where('id', $id)->update(['attempts' => $row->attempts + 1,
                'lease_token' => $token, 'lease_until' => now()->addSeconds(10), 'updated_at' => now()]);

            return [$device, $row, $token];
        }, 3);
        if (is_string($claim)) {
            return $claim;
        }
        [$device, $row, $token] = $claim;
        try {
            $wire = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            app(Transport::class)->publish(Ingress::topic($device, 'session-ready'), $wire, false, $wire['message_id']);
            DB::transaction(function () use ($row, $token) {
                Coop::whereKey($row->coop_id)->lockForUpdate()->firstOrFail();
                $changed = DB::table('v21_session_replies')->where('id', $row->id)->where('lease_token', $token)
                    ->update(['status' => 'published', 'lease_token' => null, 'lease_until' => null, 'reason' => null, 'updated_at' => now()]);
                if ($changed && DB::table('v21_session_replies')->where('device_id', $row->device_id)->max('id') === $row->id) {
                    DB::table('v2_sessions')->where('device_id', $row->device_id)->where('boot_id', $row->boot_id)->where('current', true)
                        ->update(['enrolled_until' => $row->expires_at]);
                }
            });

            return 'published';
        } catch (\Throwable) {
            DB::table('v21_session_replies')->where('id', $id)->where('lease_token', $token)->update(['lease_token' => null,
                'lease_until' => null, 'reason' => 'transport_retry', 'next_attempt_at' => now()->addSeconds(5), 'updated_at' => now()]);

            return 'retry';
        }
    }
}
