<?php

use App\Services\Firmware\V21\Contract;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
while (($line = fgets(STDIN)) !== false) {
    try {
        $input = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        (new Contract)->validate($input['schema'], $input['payload'], $input['now']);
        echo json_encode(['ok' => true])."\n";
    } catch (Throwable $e) {
        echo json_encode(['ok' => false])."\n";
    }
}
