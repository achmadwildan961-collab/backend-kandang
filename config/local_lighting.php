<?php

return [
    // Deployment-owned opt-in for the existing isolated transport only. No env/HTTP activation.
    'enabled' => false,
    // Registered identifier => ['coop_id' => int, 'contract' => 'poultriq_local_lighting_v1',
    // 'firmware_sha256' => reviewed build hash, 'review_reference' => evidence reference,
    // 'expires_at' => UTC approval deadline]. Empty until a separate reviewed staging setup.
    'devices' => [],
];
