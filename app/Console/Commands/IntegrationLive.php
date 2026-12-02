<?php

namespace App\Console\Commands;

use App\Services\Integration\Live\Preflight;
use App\Services\Integration\Live\Profile;
use App\Services\Integration\Live\Worker;
use Illuminate\Console\Command;

class IntegrationLive extends Command
{
    protected $signature = 'integration:v21-staging {--profile= : Protected staging JSON profile} {--preflight : Validate only, no network} {--once} {--max-seconds=45}';

    protected $description = 'Signed MQTT V2.1 on isolated loopback staging; physical outputs locked';

    public function handle(Worker $worker): int
    {
        try {
            if ($this->option('profile')) {
                Profile::load((string) $this->option('profile'));
            }
            Preflight::check();
        } catch (\Throwable) {
            $this->error('NO-GO: isolated staging preflight failed. No broker connection.');

            return self::FAILURE;
        }
        if ($this->option('preflight')) {
            $this->info('Staging preflight passed; this is not deployment/hardware acceptance.');

            return self::SUCCESS;
        }
        $stop = false;
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            foreach ([SIGTERM, SIGINT] as $signal) {
                pcntl_signal($signal, function () use (&$stop) {
                    $stop = true;
                });
            }
        }
        $delay = 1;
        do {
            try {
                $worker->session(function () use (&$stop) {
                    return $stop;
                }, max(1, (int) $this->option('max-seconds')));
                $delay = 1;
                if ($this->option('once')) {
                    return self::SUCCESS;
                }
            } catch (\Throwable) {
                $this->warn('Staging session failed; bounded reconnect pending.');
                if ($this->option('once') || ! Preflight::enabled()) {
                    return self::FAILURE;
                }
                for ($i = 0; $i < $delay * 10 && ! $stop; $i++) {
                    usleep(100000);
                }
                $delay = min(10, $delay * 2);
            }
        } while (! $stop);

        return self::SUCCESS;
    }
}
