<?php

use App\Jobs\DrainIntegrations;
use App\Models\Coop;
use App\Services\Calibration\BenchControl;
use App\Services\Integration\V2\Sweep;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('mqtt:check-devices')->everyMinute()->withoutOverlapping();

Artisan::command('integration:v2-sweep', function () {
    foreach (Coop::whereIn('id', DB::table('bench_calibration_revisions')->select('coop_id'))->cursor() as $coop) {
        app(BenchControl::class)->evaluate($coop);
    }
    app(Sweep::class)->run();
    $this->info('V2 monitoring/outbox sweep complete; live transport remains disabled.');
})->purpose('Evaluate opt-in V2 alerts and bounded test-only outbox');
Schedule::command('integration:v2-sweep')->everyTenSeconds()->withoutOverlapping();

Artisan::command('integration:queue', function () {
    DrainIntegrations::dispatch()->afterCommit();
    $this->info('Integration sweep queued; external transports remain disabled.');
})->purpose('Queue a bounded integration outbox sweep (external delivery disabled)');
