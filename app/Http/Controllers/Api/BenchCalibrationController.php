<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Coop;
use App\Services\Calibration\BenchConfiguration;
use App\Services\Calibration\BenchControl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class BenchCalibrationController extends Controller
{
    public function show(Coop $coop, BenchConfiguration $configuration, BenchControl $control)
    {
        Gate::authorize('view', $coop);

        return response()->json(['data' => ['calibration' => $configuration->current($coop),
            'preview' => $control->evaluate($coop), 'physical_outputs_enabled' => false]]);
    }

    public function update(Request $request, Coop $coop, BenchConfiguration $configuration, BenchControl $control)
    {
        Gate::authorize('updateSettings', $coop);
        $saved = $configuration->save($coop, $request->user(), $request->all());

        return response()->json(['data' => ['calibration' => $saved, 'preview' => $control->evaluate($coop),
            'physical_outputs_enabled' => false, 'firmware_delivery' => 'blocked_unsupported_policy']]);
    }
}
