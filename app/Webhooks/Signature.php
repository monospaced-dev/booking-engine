<?php

namespace App\Webhooks;

/**
 * Booking-Engine-Signature: t=<unix seconds>,v1=<hex HMAC-SHA256>. The HMAC
 * covers "<t>.<raw body>" under the endpoint's secret, so a receiver can tell
 * the message came from the engine, was not altered, and is recent.
 */
class Signature
{
    public const HEADER = 'Booking-Engine-Signature';

    public static function header(string $secret, int $timestamp, string $body): string
    {
        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }
}
