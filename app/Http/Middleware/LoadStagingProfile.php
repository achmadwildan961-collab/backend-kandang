<?php

namespace App\Http\Middleware;

use App\Services\Integration\Live\Profile;
use Closure;
use Illuminate\Http\Request;

final class LoadStagingProfile
{
    public function handle(Request $request, Closure $next)
    {
        if (! Profile::runtimeConfigured()) {
            return $next($request);
        }
        $previous = config('integration_live');
        try {
            try {
                // Ignore forwarded headers; this software profile is loopback-only.
                if ($request->server('REMOTE_ADDR') !== '127.0.0.1') {
                    throw new \InvalidArgumentException;
                }
                Profile::loadRuntime();
            } catch (\Throwable) {
                return response()->json(['message' => 'Isolated staging profile unavailable.', 'errors' => (object) []], 503);
            }

            return $next($request);
        } finally {
            config(['integration_live' => $previous]);
        }
    }
}
