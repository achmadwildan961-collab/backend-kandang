<?php

namespace App\Services\Integration\Live;

use App\Services\Integration\MqttTransport;
use App\Services\Integration\V2\Boundary;

/** Does not replace or rebind the legacy fake transport or canPublish gate. */
final class Channel
{
    public static function enabled(): bool
    {
        return Boundary::canPublish() || Preflight::enabled();
    }

    public static function name(): string
    {
        return Boundary::canPublish() ? 'simulation' : 'signed_staging';
    }

    public static function publish(string $topic, array $wire, bool $retained, string $id): void
    {
        if (Boundary::canPublish()) {
            app(MqttTransport::class)->publish($topic, $wire, $retained, $id);
        } else {
            app(Transport::class)->publish($topic, $wire, $retained, $id);
        }
    }
}
