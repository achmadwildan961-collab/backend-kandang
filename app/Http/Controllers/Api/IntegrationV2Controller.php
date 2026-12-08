<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Coop;
use App\Services\Calibration\BenchControl;
use App\Services\Integration\Live\Preflight;
use App\Services\Integration\LocalLighting\Control;
use App\Services\Integration\V2\Boundary;
use App\Services\Integration\V2\Configuration;
use App\Services\Integration\V2\Lighting;
use App\Services\Integration\V2\Monitor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class IntegrationV2Controller extends Controller
{
    public function configuration(Coop $coop)
    {
        Gate::authorize('view', $coop);

        return response()->json(['data' => ['schema_version' => 2, 'configurations' => $coop->devices()->where('type', 'esp32')->get()
            ->map(fn ($device) => ['device_identifier' => $device->device_identifier, 'configuration' => app(Configuration::class)->current($device)]),
            'live_delivery_enabled' => false, 'signed_staging_delivery_enabled' => Preflight::enabled(),
            'physical_commands_enabled' => false, 'demo_only' => true]]);
    }

    public function update(Request $request, Coop $coop)
    {
        Gate::authorize('updateSettings', $coop);
        $data = $this->validateInput($request, ['device_identifier' => 'required|string|max:100',
            'expected_config_version' => 'required|integer|min:0|max:2147483646', 'ttl_seconds' => 'required|integer|min:1|max:3600',
            'settings' => 'required|array']);
        $device = $coop->devices()->where('device_identifier', $data['device_identifier'])->where('type', 'esp32')->firstOrFail();
        $result = $this->contractCall(fn () => app(Configuration::class)->save($coop, $device, $data['settings'],
            (int) $data['expected_config_version'], (int) $data['ttl_seconds'], $request->user()));

        return response()->json(['data' => $result]);
    }

    public function command(Request $request, Coop $coop)
    {
        Gate::authorize('updateSettings', $coop);
        if ($request->has('protocol')) {
            $data = $this->validateInput($request, ['protocol' => 'required|in:poultriq_local_lighting_v1',
                'device_identifier' => 'required|string|max:100', 'request_id' => 'required|uuid',
                'lighting_revision' => 'required|integer|min:1|max:2147483646', 'desired_state' => 'required|boolean',
                'ttl_seconds' => 'required|integer|min:1|max:30']);
            abort_unless(is_bool($data['desired_state']), 422, 'A JSON boolean is required.');
            $device = $coop->devices()->where('device_identifier', $data['device_identifier'])->where('type', 'esp32')->firstOrFail();
            $row = $this->contractCall(fn () => app(Control::class)->command($device, $request->user(), $data['request_id'],
                (int) $data['lighting_revision'], $data['desired_state'], (int) $data['ttl_seconds']));

            return response()->json(['data' => $this->delivery($row)], 202);
        }
        $data = $this->validateInput($request, ['device_identifier' => 'required|string|max:100', 'request_id' => 'required|uuid',
            'config_version' => 'required|integer|min:1|max:2147483647', 'desired_state' => 'required|boolean',
            'ttl_seconds' => 'required|integer|min:1|max:30']);
        if (! is_bool($data['desired_state'])) {
            throw ValidationException::withMessages(['desired_state' => 'A JSON boolean is required.']);
        }
        $device = $coop->devices()->where('device_identifier', $data['device_identifier'])->where('type', 'esp32')->firstOrFail();
        $row = $this->contractCall(fn () => app(Lighting::class)->manual($device, $request->user(), $data['request_id'],
            (int) $data['config_version'], $data['desired_state'], (int) $data['ttl_seconds']));

        return response()->json(['data' => $this->delivery($row)], 202);
    }

    public function monitoring(Coop $coop, Monitor $monitor)
    {
        Gate::authorize('view', $coop);

        return response()->json(['data' => ['devices' => $coop->devices()->where('type', 'esp32')->get()->map(fn ($d) => $monitor->device($d)),
            'thermal_authority' => 'esp32_edge', 'physical_commands_enabled' => false, 'live_delivery_enabled' => false,
            'signed_staging_delivery_enabled' => Preflight::enabled(),
            'bench_control' => app(BenchControl::class)->evaluate($coop)]]);
    }

    public function deliveries(Coop $coop)
    {
        Gate::authorize('view', $coop);

        return response()->json(DB::table('v2_deliveries')->where('coop_id', $coop->id)->latest('id')->paginate(50)
            ->through(fn ($row) => $this->delivery($row)));
    }

    public function notifications(Request $request, Coop $coop)
    {
        Gate::authorize('view', $coop);

        return response()->json($request->user()->notifications()->where('coop_id', $coop->id)
            ->whereHas('systemEvent', fn ($q) => $q->whereIn('event_type', ['phase8_4_v2_abnormal', 'phase8_4_v2_recovery']))
            ->with('systemEvent')->latest('id')->paginate(50));
    }

    private function delivery(object $row): array
    {
        return ['id' => $row->id, 'device_id' => $row->device_id, 'kind' => $row->kind, 'message_id' => $row->message_id,
            'config_version' => $row->config_version, 'status' => $row->status, 'reason' => $row->reason,
            'expired' => Boundary::time($row->expires_at)->lte(now()), 'attempts' => $row->attempts,
            'payload' => json_decode($row->payload, true), 'published_at' => $row->published_at,
            'acknowledged_at' => $row->acknowledged_at, 'applied_at' => $row->applied_at,
            'physical_verified' => false];
    }

    private function validateInput(Request $request, array $rules): array
    {
        if (array_diff(array_keys($request->all()), array_keys($rules))) {
            throw ValidationException::withMessages(['payload' => 'Unknown request fields.']);
        }

        return $request->validate($rules);
    }

    private function contractCall(callable $action)
    {
        try {
            return $action();
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['contract' => $e->getMessage()]);
        }
    }
}
