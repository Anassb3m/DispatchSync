<?php

namespace App\DispatchSync;

final class WebhookSignature
{
    public const MAX_CLOCK_SKEW_SECONDS = 300;

    public const MAX_BODY_BYTES = 16384;

    public static function sign(string $secret, string $timestamp, string $body): string
    {
        return 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    public static function valid(string $secret, ?string $timestamp, ?string $signature, string $body, int $now): bool
    {
        if (strlen($secret) < 32 || $timestamp === null || $signature === null
            || ! preg_match('/\A[0-9]{10}\z/D', $timestamp)
            || ! preg_match('/\Asha256=[a-f0-9]{64}\z/D', $signature)
            || strlen($body) > self::MAX_BODY_BYTES
            || abs($now - (int) $timestamp) > self::MAX_CLOCK_SKEW_SECONDS) {
            return false;
        }

        return hash_equals(self::sign($secret, $timestamp, $body), $signature);
    }
}
