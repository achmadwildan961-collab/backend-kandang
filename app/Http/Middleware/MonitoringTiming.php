<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class MonitoringTiming
{
    public function handle(Request $request, Closure $next)
    {
        if (! config('monitoring.timing_diagnostics') || ! $request->isMethod('GET')) {
            return $next($request);
        }
        $started = hrtime(true);
        $response = $next($request);
        $route = $request->route()?->uri();
        if ($route && preg_match('~(?:sensors/latest|devices|events|notifications|lighting|integration)~', $route)) {
            $ms = round((hrtime(true) - $started) / 1e6, 3);
            $response->headers->set('X-Monitoring-Duration-Ms', (string) $ms);
            // Route template only. No IDs, query, body, headers, SQL or secrets.
            Log::info('Monitoring request timing.', ['route' => $route, 'status' => $response->getStatusCode(), 'duration_ms' => $ms, 'completed_at' => now()->toISOString()]);
        }

        return $response;
    }
}
