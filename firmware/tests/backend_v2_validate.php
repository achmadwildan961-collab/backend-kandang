<?php

use App\Services\Firmware\V2\Contract;
use App\Services\Firmware\V2\DemoControlPreview;
use App\Services\Integration\CanonicalPayload;

// No Laravel boot/providers/.env/database. Pure Phase A services only.
require dirname(__DIR__, 2).'/vendor/autoload.php';
while (($line = fgets(STDIN)) !== false) {
    try {
        $r = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        if ($r['mode'] === 'canonical') {
            $p = $r['payload'];
            $p['payload_hash'] = Contract::hash($p);
            $result = ['wire' => CanonicalPayload::encode($p), 'payload' => $p];
        } elseif ($r['mode'] === 'control') {
            $engine = new DemoControlPreview(1, 'ESP32_DEVICE_A', 'ESP32_DEVICE_B');
            $memory = [];
            $result = [];
            foreach ($r['inputs'] as $input) {
                if ($input['reboot'] ?? false) {
                    $memory = [];
                }
                $value = $engine->evaluate($input['config'] ?? $r['config'], $input, $memory);
                $memory = $value['memory'];
                $result[] = $value['demand'];
            }
        } else {
            (new Contract)->validate($r['schema'], $r['payload']);
            $result = ['ok' => true];
        }
        echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_THROW_ON_ERROR).PHP_EOL;
    }
}
