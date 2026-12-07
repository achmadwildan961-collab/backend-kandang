<?php

namespace App\Services\Calibration;

use App\Models\Coop;
use App\Models\User;
use App\Services\EventRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class BenchConfiguration
{
    public function current(Coop $coop): ?array
    {
        $row = DB::table('bench_calibration_revisions')->where('coop_id', $coop->id)->orderByDesc('revision')->first();
        $config = $row ? json_decode($row->configuration, true) : null;

        return $row ? ['revision' => $row->revision, 'device_id' => $row->device_id,
            'confirmed_by' => $row->confirmed_by, 'created_at' => $row->created_at,
            'configuration' => is_array($config) ? $config : []] : null;
    }

    public function enabled(Coop $coop): bool
    {
        $current = $this->current($coop);

        // A corrupt revision must not silently restore legacy control/publication.
        return $current !== null && ($current['configuration']['enabled'] ?? null) !== false;
    }

    public function rules(): array
    {
        return ['policy' => 'required|in:bench_adc_v1', 'enabled' => 'required|boolean',
            'device_id' => 'required|integer|min:1', 'ttl_seconds' => 'required|integer|between:60,86400',
            'min_lux' => 'required|numeric|between:0,65535', 'max_lux' => 'required|numeric|gt:min_lux|max:65535',
            'gas_calibration' => 'present|nullable|array:baseline_adc,unit,sensor_identifier,response_direction,confirmed,measured_at,sample_count,reference',
            'gas_calibration.baseline_adc' => 'required_with:gas_calibration|numeric|gt:0|max:4095',
            'gas_calibration.unit' => 'required_with:gas_calibration|in:adc',
            'gas_calibration.sensor_identifier' => 'required_with:gas_calibration|in:gas_adc',
            'gas_calibration.response_direction' => 'required_with:gas_calibration|in:increasing,decreasing,unknown',
            'gas_calibration.confirmed' => 'required_with:gas_calibration|boolean',
            'gas_calibration.measured_at' => 'required_with:gas_calibration|date|before_or_equal:now',
            'gas_calibration.sample_count' => 'required_with:gas_calibration|integer|min:3|max:1000000',
            'gas_calibration.reference' => 'required_with:gas_calibration|string|min:3|max:500'];
    }

    public function valid(array $config): bool
    {
        return Validator::make($config, $this->rules())->passes() && is_bool($config['enabled'] ?? null)
            && (($config['gas_calibration'] ?? null) === null || ($config['gas_calibration']['confirmed'] ?? null) === true)
            && isset($config['expires_at']) && is_string($config['expires_at']) && strtotime($config['expires_at']) !== false;
    }

    public function save(Coop $coop, User $actor, array $input): array
    {
        $rules = $this->rules() + ['expected_revision' => 'required|integer|between:0,2147483646'];
        if (array_diff(array_keys($input), array_keys($rules))) {
            throw ValidationException::withMessages(['payload' => 'Unknown fields.']);
        }
        $data = Validator::make($input, $rules)->validate();
        if (! is_bool($data['enabled']) || ($data['gas_calibration'] !== null && $data['gas_calibration']['confirmed'] !== true)) {
            throw ValidationException::withMessages(['payload' => 'JSON booleans required; baseline requires explicit operator confirmation.']);
        }

        return DB::transaction(function () use ($coop, $actor, $data) {
            $coop = Coop::whereKey($coop->id)->lockForUpdate()->firstOrFail();
            abort_unless($actor->fresh()->isAdmin() && $actor->fresh()->canAccessCoop($coop), 403);
            $device = $coop->devices()->whereKey($data['device_id'])->where('type', 'esp32')->firstOrFail();
            $previous = $this->current($coop);
            abort_if(($previous['revision'] ?? 0) !== (int) $data['expected_revision'], 409, 'Calibration revision conflict.');
            $revision = $data['expected_revision'] + 1;
            unset($data['expected_revision']);
            $data['expires_at'] = now()->addSeconds($data['ttl_seconds'])->toISOString();
            DB::table('bench_calibration_revisions')->insert(['coop_id' => $coop->id, 'device_id' => $device->id,
                'revision' => $revision, 'configuration' => json_encode($data, JSON_THROW_ON_ERROR),
                'confirmed_by' => $actor->id, 'created_at' => now()]);
            app(EventRecorder::class)->record($coop, 'configuration_changed', 'info', 'Bench calibration revised',
                'Backend bench preview only; firmware delivery and physical outputs remain blocked.',
                ['source' => 'configuration', 'policy' => 'bench_adc_v1', 'revision' => $revision,
                    'previous_revision' => $previous['revision'] ?? 0, 'changed_by' => $actor->id], $device->id);

            return $this->current($coop);
        }, 3);
    }
}
