<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Coop;
use App\Services\Integration\LocalLighting\Control;
use App\Services\Integration\V2\LightControl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class LightControlController extends Controller
{
    public function show(Request $request, Coop $coop, LightControl $control)
    {
        Gate::authorize('view', $coop);
        $request->validate(['device_identifier' => 'sometimes|string|max:100']);
        $devices = $coop->devices()->where('type', 'esp32');
        if ($request->has('device_identifier')) {
            $device = $devices->where('device_identifier', $request->string('device_identifier')->toString())->firstOrFail();
        } else {
            $candidates = $devices->limit(2)->get();
            $device = $candidates->count() === 1 ? $candidates->first() : null;
        }

        return response()->json(['data' => $control->snapshot($coop, $device)])->header('Cache-Control', 'no-store');
    }

    public function mode(Request $request, Coop $coop, LightControl $control)
    {
        Gate::authorize('updateSettings', $coop);
        if ($request->has('protocol')) {
            abort_if(array_diff(array_keys($request->all()), ['device_identifier', 'protocol', 'request_id', 'lighting_mode', 'expected_lighting_revision', 'ttl_seconds']), 422, 'Unknown local lighting fields.');
            $data = $request->validate(['protocol' => 'required|in:poultriq_local_lighting_v1', 'device_identifier' => 'required|string|max:100',
                'request_id' => 'required|uuid', 'lighting_mode' => 'required|in:auto,manual',
                'expected_lighting_revision' => 'required|integer|min:1|max:2147483646', 'ttl_seconds' => 'required|integer|min:1|max:30']);
            $device = $coop->devices()->where('type', 'esp32')->where('device_identifier', $data['device_identifier'])->firstOrFail();
            try {
                $row = app(Control::class)->mode($device, $request->user(), $data['request_id'],
                    (int) $data['expected_lighting_revision'], $data['lighting_mode'], (int) $data['ttl_seconds']);
            } catch (\InvalidArgumentException $e) {
                throw ValidationException::withMessages(['contract' => $e->getMessage()]);
            }

            return response()->json(['data' => $control->snapshot($coop, $device), 'request_id' => $row->message_id], 202);
        }
        abort_if(array_diff(array_keys($request->all()), ['device_identifier', 'lighting_mode', 'expected_config_version']), 422, 'Unknown fields.');
        $data = $request->validate(['device_identifier' => 'required|string|max:100', 'lighting_mode' => 'required|in:auto,manual',
            'expected_config_version' => 'required|integer|min:1|max:2147483646']);
        $device = $coop->devices()->where('type', 'esp32')->where('device_identifier', $data['device_identifier'])->firstOrFail();

        return response()->json(['data' => $control->mode($coop, $device, $request->user(), $data['lighting_mode'], (int) $data['expected_config_version'])], 202);
    }
}
