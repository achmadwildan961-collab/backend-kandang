<?php

namespace App\Services\Integration\Live;

use App\Services\Integration\V2\Boundary;

final class Profile
{
    public static function load(string $file, ?string $sha256 = null): void
    {
        Boundary::require(app()->environment(['testing', 'staging']) && is_file($file) && filesize($file) <= 8192,
            'Protected staging profile required.');
        if (DIRECTORY_SEPARATOR !== '\\') {
            Boundary::require((fileperms($file) & 0077) === 0, 'Staging profile must be owner-only.');
        }
        $raw = file_get_contents($file);
        Boundary::require(is_string($raw) && strlen($raw) <= 8192, 'Invalid staging profile.');
        if ($sha256 !== null) {
            Boundary::require(preg_match('/\A[0-9a-f]{64}\z/', $sha256) === 1
                && hash_equals($sha256, hash('sha256', $raw)), 'Staging profile digest mismatch.');
        }
        try {
            $settings = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \InvalidArgumentException('Invalid staging profile.');
        }
        Boundary::require(is_array($settings) && ! array_diff(array_keys($settings), array_keys(config('integration_live'))), 'Unknown profile settings.');
        Boundary::require($sha256 === null || ! array_diff(array_keys(config('integration_live')), array_keys($settings)),
            'Pinned runtime profile must specify every staging setting.');
        $previous = config('integration_live');
        try {
            config(['integration_live' => array_replace($previous, $settings)]);
            Preflight::check();
        } catch (\Throwable $e) {
            config(['integration_live' => $previous]);
            throw $e;
        }
    }

    public static function runtimeConfigured(): bool
    {
        return getenv('POULTRIQ_STAGING_PROFILE') !== false || getenv('POULTRIQ_STAGING_PROFILE_SHA256') !== false;
    }

    public static function loadRuntime(?string $explicit = null): void
    {
        if (! self::runtimeConfigured()) {
            if ($explicit !== null) {
                self::load($explicit);
            }

            return;
        }
        $file = getenv('POULTRIQ_STAGING_PROFILE');
        $hash = getenv('POULTRIQ_STAGING_PROFILE_SHA256');
        $resolved = is_string($file) && $file !== '' ? realpath($file) : false;
        $normalize = fn (string $path) => strtolower(str_replace('\\', '/', $path));
        Boundary::require($resolved !== false && is_string($hash) && $hash !== ''
            && ! str_starts_with($normalize($resolved), $normalize(realpath(base_path())).'/')
            && ($explicit === null || realpath($explicit) === $resolved), 'Pinned external staging profile required.');
        self::load($resolved, $hash);
    }
}
