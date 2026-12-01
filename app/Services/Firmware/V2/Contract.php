<?php

namespace App\Services\Firmware\V2;

use App\Services\Firmware\ContractSchema;
use App\Services\Firmware\ContractTime;
use App\Services\Integration\CanonicalPayload;
use InvalidArgumentException;

/** Offline proposal validator. No receiver, publisher, credentials or registry mutation. */
class Contract
{
    public function validate(string $kind, array $payload): void
    {
        if (! in_array($kind, ['config', 'light-command', 'report', 'ack', 'display'], true)) {
            throw new InvalidArgumentException('Unknown V2 schema.');
        }
        $schema = json_decode(file_get_contents(__DIR__."/../../../../contracts/firmware/v2/schemas/$kind.json"), true, flags: JSON_THROW_ON_ERROR);
        (new ContractSchema)->check($schema, $payload);
        foreach (['generated_at', 'expires_at', 'sent_at'] as $field) {
            if (isset($payload[$field])) {
                $time = ContractTime::parse($payload[$field])->getTimestamp();
                $this->require($time >= 1 && $time <= 2147483647, 'Timestamp outside supported range.');
            }
        }
        if (isset($payload['generated_at'], $payload['expires_at'])) {
            $ttl = $this->seconds($payload['expires_at']) - $this->seconds($payload['generated_at']);
            $this->require($ttl > 0 && $ttl <= ($kind === 'config' ? 3600 : 30), 'Invalid validity window.');
        }
        if ($kind === 'config') {
            $s = $payload['settings'];
            $this->require($s['heater_on'] < $s['heater_off'] && $s['heater_off'] <= $s['cooling_off']
                && $s['cooling_off'] < $s['cooling_on'], 'Overlapping thermal hysteresis.');
            $this->require($s['exhaust_off_simulated'] < $s['max_gas_simulated']
                && $s['max_gas_simulated'] < $s['critical_gas_simulated'], 'Invalid simulated gas hysteresis.');
            $this->require($s['min_lux'] < $s['max_lux'], 'Invalid lux hysteresis.');
            $this->require(hash_equals($payload['payload_hash'], self::hash($payload)), 'Configuration hash mismatch.');
        }
        if ($kind === 'display') {
            foreach ($payload['temperatures'] as $metric) {
                if ($metric['recorded_at'] !== null) {
                    $recorded = $this->seconds($metric['recorded_at']);
                    $this->require($recorded >= 1 && $recorded <= $this->seconds($payload['generated_at']), 'Invalid display sample time.');
                }
                if ($metric['status'] === 'fresh') {
                    $this->require($metric['value'] !== null && $metric['recorded_at'] !== null
                        && $this->seconds($payload['generated_at']) - $recorded < 30, 'Invalid fresh display value.');
                } else {
                    $this->require($metric['value'] === null, 'Unavailable display value must be null.');
                }
            }
        }
    }

    /** $accepted is a previously validated, trusted persisted snapshot, not incoming wire data. */
    public function configuration(array $payload, int $now, int $coop, string $device, ?array $accepted = null): string
    {
        $this->validate('config', $payload);
        $this->scope($payload, $coop, $device);
        $this->current($payload, $now);
        if ($accepted !== null) {
            $this->validate('config', $accepted);
            $this->scope($accepted, $coop, $device);
            $this->require($payload['config_version'] >= $accepted['config_version'], 'Configuration replay.');
            if ($payload['config_version'] === $accepted['config_version']) {
                $this->require(hash_equals($accepted['payload_hash'], $payload['payload_hash']), 'Version collision.');

                return 'duplicate';
            }
            $this->require($payload['message_id'] !== $accepted['message_id'], 'Message ID reused.');
        }

        return 'accepted';
    }

    /** Authorization is supplied by a trusted caller; it is never accepted from JSON. */
    public function manualLight(array $payload, array $config, int $now, string $boot, bool $authorizedAdmin): bool
    {
        $this->validate('light-command', $payload);
        $this->validate('config', $config);
        $this->current($config, $now);
        $this->scope($payload, $config['coop_id'], $config['device_identifier']);
        $this->current($payload, $now);
        $this->require($authorizedAdmin && $config['settings']['lighting_mode'] === 'manual'
            && $payload['mode'] === 'manual' && $payload['boot_id'] === $boot
            && $payload['config_version'] === $config['config_version'], 'Manual command context rejected.');

        return $payload['desired_state'];
    }

    public static function hash(array $payload): string
    {
        unset($payload['payload_hash']);

        return hash('sha256', CanonicalPayload::encode($payload));
    }

    private function current(array $payload, int $now): void
    {
        $this->require($this->seconds($payload['generated_at']) <= $now
            && $now < $this->seconds($payload['expires_at']), 'Future or expired payload.');
    }

    private function scope(array $payload, int $coop, string $device): void
    {
        $this->require($payload['coop_id'] === $coop && $payload['device_identifier'] === $device, 'Scope mismatch.');
    }

    private function seconds(string $time): int
    {
        return ContractTime::parse($time)->getTimestamp();
    }

    private function require(bool $valid, string $message): void
    {
        if (! $valid) {
            throw new InvalidArgumentException($message);
        }
    }
}
