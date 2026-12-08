<?php

namespace App\Services\Integration\LocalLighting;

use App\Services\Firmware\ContractSchema;
use App\Services\Firmware\ContractTime;
use App\Services\Integration\V2\Boundary;

final class Contract
{
    public const MARKER = 'poultriq_local_lighting_v1';

    public function validate(array $wire, ?int $now = null): void
    {
        $kind = $wire['kind'] ?? '';
        Boundary::require(in_array($kind, ['lighting_mode', 'lighting_command', 'lighting_ack', 'lighting_report'], true), 'Unknown local lighting kind.');
        $schema = json_decode(file_get_contents(base_path("contracts/firmware/local_lighting_v1/schemas/$kind.json")), true, flags: JSON_THROW_ON_ERROR);
        (new ContractSchema)->check($schema, $wire);
        $start = ContractTime::parse($wire['generated_at'] ?? $wire['sent_at'])->timestamp;
        $end = ContractTime::parse($wire['expires_at'])->timestamp;
        Boundary::require($start > 0 && $end <= 2147483647 && $end > $start && $end - $start <= 30, 'Invalid lighting TTL.');
        if ($now !== null) {
            Boundary::require($start <= $now && $end > $now, 'Stale/future lighting payload.');
        }
        if ($kind === 'lighting_ack') {
            Boundary::require(match ($wire['status']) {
                'accepted' => $wire['reason'] === null && $wire['gpio_state'] === null,
                'applied' => $wire['reason'] === null && is_bool($wire['gpio_state']),
                'rejected' => $wire['reason'] !== null && $wire['gpio_state'] === null,
            }, 'ACK status/reason/GPIO mismatch.');
        }
        if ($kind === 'lighting_report') {
            Boundary::require($wire['mode'] === 'auto'
                ? $wire['authority'] === 'local_auto' && $wire['override_expires_at'] === null
                : $wire['authority'] === 'remote_manual' && $wire['last_request_id'] !== null && $wire['override_expires_at'] !== null,
                'Report authority mismatch.');
            if ($wire['override_expires_at'] !== null) {
                $lease = ContractTime::parse($wire['override_expires_at'])->timestamp;
                Boundary::require($lease > $start && $lease - $start <= 30 && $end <= $lease, 'Report lease expired.');
            }
        }
    }

    public function strictJson(string $raw, array $wire): void
    {
        // This protocol is a flat object of scalars. Reject duplicate (including escaped) keys
        // before json_decode's last-key-wins behavior can hide a signed ambiguity.
        Boundary::require(str_starts_with(ltrim($raw), '{'), 'Lighting object required.');
        preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"\s*:/s', $raw, $matches);
        $keys = array_map(fn ($key) => json_decode('"'.$key.'"', true, flags: JSON_THROW_ON_ERROR), $matches[1]);
        Boundary::require(count($keys) === count($wire) && count(array_unique($keys)) === count($keys), 'Duplicate lighting JSON key.');
    }
}
