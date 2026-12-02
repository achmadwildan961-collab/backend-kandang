<?php

namespace App\Services\Firmware\V21;

use App\Services\Firmware\ContractSchema;
use App\Services\Firmware\ContractTime;
use App\Services\Integration\V2\Boundary;

class Contract
{
    public function validate(string $kind, array $wire, ?int $now = null): void
    {
        Boundary::require(in_array($kind, ['session-hello', 'session-ready', 'actuator-ack'], true), 'Unknown V2.1 schema.');
        $schema = json_decode(file_get_contents(base_path("contracts/firmware/v2_1/schemas/$kind.json")), true, flags: JSON_THROW_ON_ERROR);
        (new ContractSchema)->check($schema, $wire);
        $sent = ContractTime::parse($wire['sent_at'])->timestamp;
        $expires = ContractTime::parse($wire['expires_at'])->timestamp;
        Boundary::require($sent >= 1 && $expires <= 2147483647 && $expires > $sent
            && $expires - $sent <= ($kind === 'session-ready' ? 120 : 30), 'Invalid V2.1 TTL.');
        if ($now !== null) {
            Boundary::require($sent <= $now && $now < $expires && $now - $sent < ($kind === 'session-ready' ? 120 : 30), 'Stale/future V2.1 payload.');
        }
        if ($kind === 'actuator-ack') {
            Boundary::require(match ($wire['status']) {
                'accepted' => $wire['reason'] === null && $wire['gpio_state'] === null,
                'applied' => $wire['reason'] === null && is_bool($wire['gpio_state']),
                'rejected' => $wire['reason'] !== null && $wire['gpio_state'] === null,
            }, 'ACK status/reason/GPIO mismatch.');
        }
    }
}
