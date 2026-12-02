<?php

namespace App\Services\Integration\Live;

use App\Services\Integration\V2\Boundary;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class Worker
{
    public function __construct(private Factory $factory, private Receiver $receiver, private Sweep $sweep) {}

    public function session(callable $stop, int $maxSeconds = 0): void
    {
        Preflight::check();
        Boundary::require(app()->runningUnitTests() || in_array(config('cache.default'), ['file', 'database', 'redis'], true),
            'A shared atomic lock store is required for the worker.');
        // Redis/database/file cache with shared atomic locks is required for multiple processes.
        // Bounded session exits before lease expiry; supervisor reconnects/reacquires.
        $lock = Cache::lock('phase-e-worker-'.config('integration_live.client_id'), 90);
        if (! $lock->get()) {
            throw new \RuntimeException('Staging worker already running.');
        }
        $client = null;
        try {
            $client = $this->factory->subscriber();
            $client->receiveUsing(function (string $topic, string $frame, bool $retained) {
                try {
                    $this->receiver->receive($topic, $frame, $retained);
                } catch (\InvalidArgumentException) {
                    Log::warning('Signed staging message rejected.'); // No raw payload, key or exception text.
                }
                // DB/runtime failures escape before PUBACK; reconnect retries idempotently.
            });
            $start = microtime(true);
            $last = 0.0;
            $refresh = 0.0;
            $client->registerLoopEventHandler(function ($client) use ($stop, $start, $maxSeconds, &$last, &$refresh) {
                Preflight::check();
                $now = microtime(true);
                if ($stop() || $now - $start >= min(45, $maxSeconds > 0 ? $maxSeconds : 45)) {
                    $client->interrupt();

                    return;
                }
                if ($now - $last >= 1) {
                    $generate = $now - $refresh >= 10;
                    $this->sweep->run($generate);
                    $last = $now;
                    if ($generate) {
                        $refresh = $now;
                    }
                }
            });
            $client->connect($this->factory->settings(), false);
            foreach (config('integration_live.devices') as $id => $device) {
                foreach ($device['type'] === 'esp32' ? ['session/hello', 'ack', 'actuator/status', 'actuator/ack'] : ['session/hello'] as $suffix) {
                    $client->subscribe("smart-kandang/coops/1/devices/$id/integration/v2/signed/$suffix", null, 1);
                }
            }
            $client->loop(true);
        } finally {
            try {
                if ($client?->isConnected()) {
                    $client->disconnect();
                }
            } catch (\Throwable) {
            }
            $lock->release();
        }
    }
}
