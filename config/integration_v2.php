<?php

return [
    // Transport remains test-only; changing a flag cannot activate a live publisher.
    'simulation' => false,
    'notifications_enabled' => false,
    'max_attempts' => 3,
    'retry_seconds' => 5,
    'ack_seconds' => 30,
    'lease_seconds' => 10,
    'report_seconds' => 30,
    'cooldown_seconds' => 60,
];
