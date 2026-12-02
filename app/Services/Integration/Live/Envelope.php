<?php

namespace App\Services\Integration\Live;

final class Envelope
{
    public static function mac(string $topic, string $raw, string $direction, #[\SensitiveParameter] string $key): string
    {
        // ASCII hex key is the HMAC key (not hex-decoded). Retention POLICY is signed;
        // MQTT forwards a live retained publication with RETAIN=0 to existing subscribers.
        $policy = str_ends_with($topic, '/config/threshold') ? '1' : '0';

        return hash_hmac('sha256', "poultriq-e1\n$direction\n$topic\n$policy\n$raw", $key);
    }

    public static function frame(string $topic, string $raw, string $direction, #[\SensitiveParameter] string $key): string
    {
        return self::mac($topic, $raw, $direction, $key)."\n".$raw;
    }
}
