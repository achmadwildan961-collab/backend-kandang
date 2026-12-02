<?php

return [
    // Phase E is loopback staging only. Production/LAN activation is not implemented.
    'v2_enabled' => false,
    'v21_enabled' => false,
    'acceptance' => null,
    'physical_outputs' => false,
    'host' => '127.0.0.1',
    'port' => 18885,
    'username' => null,
    'password' => null,
    'client_id' => 'poultriq-e-staging',
    'acl_sha256' => null,
    'acl_file' => null,
    // Inject through a separate protected staging bootstrap; never log/cache secrets.
    // identifier => ['coop_id'=>1, 'type'=>'esp32', 'key'=>64 lower hex chars]
    'devices' => [],
];
