<?php

namespace App\Services\Integration\Live;

use App\Services\Integration\V2\Boundary;

final class Profile
{
    public static function load(string $file): void
    {
        Boundary::require(app()->environment(['testing', 'staging']) && is_file($file) && filesize($file) <= 8192,
            'Protected staging profile required.');
        if (DIRECTORY_SEPARATOR !== '\\') {
            Boundary::require((fileperms($file) & 0077) === 0, 'Staging profile must be owner-only.');
        }
        try {
            $settings = json_decode(file_get_contents($file), true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \InvalidArgumentException('Invalid staging profile.');
        }
        Boundary::require(is_array($settings) && ! array_diff(array_keys($settings), array_keys(config('integration_live'))), 'Unknown profile settings.');
        config(['integration_live' => array_replace(config('integration_live'), $settings)]);
        Preflight::check();
    }
}
