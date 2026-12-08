<?php

namespace App\Services\Integration\LocalLighting;

use App\Models\Coop;
use App\Models\Device;
use App\Services\Firmware\StagingIdentity;
use App\Services\Integration\CanonicalPayload;
use App\Services\Integration\Live\Identity;
use App\Services\Integration\V2\Boundary;
use Illuminate\Support\Facades\DB;

class Ingress
{
    public function ingest(Device $authenticated, string $topic, array $wire, bool $retained = false, StagingIdentity|Identity|null $identity = null): string
    {
        Boundary::authenticate($authenticated, $identity);
        app(Contract::class)->validate($wire, now()->timestamp);
        Boundary::require(! $retained && in_array($wire['kind'], ['lighting_ack', 'lighting_report'], true), 'Lighting inbound kind/retain rejected.');

        return DB::transaction(function () use ($authenticated, $topic, $wire, $identity) {
            Coop::whereKey($authenticated->coop_id)->lockForUpdate()->firstOrFail();
            $d = Device::whereKey($authenticated->id)->lockForUpdate()->firstOrFail();
            Boundary::authenticate($d, $identity);
            Boundary::require(Policy::approved($d) && $d->coop_id === $authenticated->coop_id
                && $wire['coop_id'] === $d->coop_id && $wire['device_identifier'] === $d->device_identifier
                && $topic === Boundary::topic($d, $wire['kind'] === 'lighting_ack' ? 'lighting-ack' : 'report'), 'Lighting scope/protocol rejected.');
            $control = app(Control::class);
            $session = $control->session($d);
            Boundary::require($control->enrolled($d) && $session->boot_id === $wire['boot_id'], 'Lighting enrollment/boot expired.');
            $hello = DB::table('v21_session_replies')->where('device_id', $d->id)->where('boot_id', $session->boot_id)->max('hello_sent_at');
            Boundary::require($hello && Boundary::time($wire['sent_at'])->gte(Boundary::time($hello)), 'Feedback predates enrollment.');
            $hash = hash('sha256', CanonicalPayload::encode($wire));
            $receipt = DB::table('v2_receipts')->where('device_id', $d->id)->where('message_id', $wire['message_id'])->first();
            if ($receipt) {
                Boundary::require(hash_equals($receipt->payload_hash, $hash), 'Lighting ID collision.');

                return 'duplicate';
            }
            Boundary::require($wire['sequence'] > $session->last_sequence && (! $session->last_feedback_at
                || Boundary::time($wire['sent_at'])->gte(Boundary::time($session->last_feedback_at))), 'Lighting sequence/time replay.');
            $state = $control->state($d);
            if (! $state) {
                Boundary::require($wire['kind'] === 'lighting_report' && $wire['lighting_revision'] === 1
                    && $wire['mode'] === 'auto' && $wire['last_request_id'] === null, 'Initial local AUTO report required.');
                DB::table('local_lighting_states')->insert(['device_id' => $d->id, 'coop_id' => $d->coop_id, 'boot_id' => $session->boot_id,
                    'lighting_revision' => 1, 'requested_mode' => 'auto', 'created_at' => now(), 'updated_at' => now()]);
                $state = $control->state($d);
            }
            // Lost/expired mode delivery can leave the device behind the server's CAS.
            // Permit only a diagnostic AUTO report to recover liveness; never an old ACK,
            // remote authority or revision regression below the last report on this boot.
            $previousReport = $state->report ? json_decode($state->report, true) : null;
            $behind = $wire['kind'] === 'lighting_report' && $wire['mode'] === 'auto'
                && $wire['lighting_revision'] < $state->lighting_revision
                && (! $previousReport || $previousReport['boot_id'] !== $wire['boot_id']
                    || $wire['lighting_revision'] >= $previousReport['lighting_revision'])
                && ! $control->manualReady($d, $state);
            Boundary::require($wire['lighting_revision'] === $state->lighting_revision || $behind, 'Lighting revision mismatch.');
            if ($state->boot_id !== $session->boot_id) {
                Boundary::require($wire['kind'] === 'lighting_report' && $wire['mode'] === 'auto' && $wire['last_request_id'] === null,
                    'Reboot must resume local AUTO without replay.');
                DB::table('local_lighting_states')->where('id', $state->id)->update(['boot_id' => $session->boot_id,
                    'requested_mode' => 'auto', 'mode_request_id' => null, 'lease_expires_at' => null, 'report' => null, 'updated_at' => now()]);
                $state = $control->state($d);
            }
            Boundary::require($wire['gpio_state'] === null || Boundary::simulation() || Policy::physical($d), 'Physical GPIO reporting not accepted.');
            if ($wire['kind'] === 'lighting_ack') {
                $this->ack($d, $state, $wire);
            } else {
                $this->report($d, $state, $wire, $behind);
            }
            DB::table('v2_sessions')->where('id', $session->id)->update(['last_sequence' => $wire['sequence'],
                'last_feedback_at' => Boundary::time($wire['sent_at']), 'updated_at' => now()]);
            DB::table('v2_receipts')->insert(['device_id' => $d->id, 'message_id' => $wire['message_id'], 'payload_hash' => $hash, 'created_at' => now()]);

            return 'accepted';
        }, 3);
    }

    private function ack(Device $d, object $state, array $wire): void
    {
        $row = DB::table('v2_deliveries')->where('device_id', $d->id)->where('coop_id', $d->coop_id)->where('message_id', $wire['request_id'])->first();
        Boundary::require($row && in_array($row->kind, ['lighting-mode', 'lighting-command'], true)
            && in_array($row->status, ['pending', 'published', 'acknowledged'], true) && $row->attempts > 0
            && ($row->published_at || ($row->lease_until && Boundary::time($row->lease_until)->isFuture())), 'Unsent/terminal lighting ACK.');
        $command = json_decode($row->payload, true);
        app(Control::class)->validateDelivery($row, $d, $command);
        Boundary::require($wire['mode'] === $command['mode'] && $wire['expires_at'] === $command['expires_at']
            && Boundary::time($wire['sent_at'])->gte(Boundary::time($command['generated_at'])), 'ACK command/expiry mismatch.');
        Boundary::require($wire['status'] !== 'applied' || Boundary::simulation() || Policy::physical($d), 'Physical applied ACK not accepted.');
        if ($wire['status'] === 'applied' && $row->kind === 'lighting-command') {
            Boundary::require($wire['gpio_state'] === $command['desired_state'], 'Applied GPIO differs from request.');
        }
        $old = DB::table('local_lighting_acks')->where('request_id', $wire['request_id'])->first();
        $previous = $old ? json_decode($old->payload, true)['status'] : null;
        Boundary::require($previous === null || $previous === 'accepted' || $previous === $wire['status'], 'Terminal ACK regression.');
        DB::table('local_lighting_acks')->updateOrInsert(['request_id' => $wire['request_id']], ['device_id' => $d->id, 'coop_id' => $d->coop_id,
            'payload' => CanonicalPayload::encode($wire), 'created_at' => $old?->created_at ?? now(), 'updated_at' => now()]);
        DB::table('v2_deliveries')->where('id', $row->id)->update(['status' => $wire['status'] === 'rejected' ? 'failed' : 'acknowledged',
            'reason' => $wire['reason'], 'acknowledged_at' => Boundary::time($wire['sent_at']), 'lease_token' => null, 'lease_until' => null, 'updated_at' => now()]);
        // ACK never populates GPIO reports, applied_at, or thermal configuration ACKs.
    }

    private function report(Device $d, object $state, array $wire, bool $behind): void
    {
        if ($wire['mode'] === 'manual') {
            Boundary::require(app(Control::class)->manualReady($d, $state)
                && $wire['override_expires_at'] === Boundary::time($state->lease_expires_at)->format('Y-m-d\TH:i:s\Z'), 'Report manual authority mismatch.');
        } elseif (! $behind && $state->requested_mode === 'manual' && $state->lease_expires_at && Boundary::time($state->lease_expires_at)->isFuture()) {
            $ack = DB::table('local_lighting_acks')->where('request_id', $state->mode_request_id)->first();
            Boundary::require($ack && json_decode($ack->payload, true)['status'] === 'rejected', 'AUTO report conflicts with active manual lease.');
        }
        if ($wire['last_request_id'] !== null) {
            $row = DB::table('v2_deliveries')->where('device_id', $d->id)->where('coop_id', $d->coop_id)->where('message_id', $wire['last_request_id'])->first();
            $command = $row ? json_decode($row->payload, true) : null;
            Boundary::require($row && in_array($row->kind, ['lighting-mode', 'lighting-command'], true) && $row->published_at
                && $row->boot_id === $wire['boot_id'] && $command['lighting_revision'] === $wire['lighting_revision']
                && Boundary::time($wire['sent_at'])->gte(Boundary::time($command['generated_at'])), 'Report request mismatch.');
            if ($wire['mode'] === 'manual' && $row->kind === 'lighting-command') {
                Boundary::require(DB::table('v2_deliveries')->where('device_id', $d->id)->where('kind', 'lighting-command')->max('id') === $row->id
                    && $row->reason === null && Boundary::time($row->expires_at)->isFuture(), 'Report targets old command.');
            }
        }
        DB::table('local_lighting_states')->where('id', $state->id)->update(['report' => CanonicalPayload::encode($wire), 'updated_at' => now()]);
    }
}
