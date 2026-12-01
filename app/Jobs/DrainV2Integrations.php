<?php

namespace App\Jobs;

use App\Services\Integration\V2\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class DrainV2Integrations implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(Dispatcher $dispatcher): void
    {
        $dispatcher->run();
    }
}
