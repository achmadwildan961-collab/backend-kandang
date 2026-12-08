<?php

namespace App\Services\Integration\Live;

use App\Services\Integration\LocalLighting\Contract;
use App\Services\Integration\V2\Boundary;
use App\Services\Integration\V2\Feedback;
use App\Services\Integration\V21\Ingress;

class Receiver
{
    public function receive(string $topic, string $frame, bool $retained): string
    {
        [$identity, $device, $logical, $wire] = Identity::verify($topic, $frame, $retained);
        if (($wire['contract'] ?? null) === Contract::MARKER) {
            app(Contract::class)->strictJson(substr($frame, 65), $wire);

            return app(\App\Services\Integration\LocalLighting\Ingress::class)->ingest($device, $logical, $wire, false, $identity);
        }
        if (in_array($wire['kind'] ?? null, ['session_hello', 'command_ack'], true)) {
            return app(Ingress::class)->ingest($device, $logical, $wire, false, $identity)['result'];
        }
        // No physical GPIO driver exists in Phase E. A signed report still cannot
        // manufacture GPIO feedback. Config ACK 'applied' means NVS only.
        if (($wire['kind'] ?? null) === 'report') {
            Boundary::require(isset($wire['states']) && is_array($wire['states'])
                && count(array_filter($wire['states'], fn ($v) => $v !== null)) === 0, 'GPIO driver is disabled.');
        }

        return app(Feedback::class)->ingest($device, $logical, $wire, false, $identity);
    }
}
