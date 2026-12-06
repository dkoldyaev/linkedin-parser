<?php

declare(strict_types=1);

namespace App\Service\Billing\Gateway;

/**
 * "t=<unix>,v1=<hex hmac-sha256 of "<t>.<raw body>">" signatures: Stripe's webhook scheme, also used by the mock gateway.
 */
final class TimestampedHmacSignature
{
    public const TOLERANCE_SECONDS = 300;

    public static function sign(string $payload, string $secret, int $timestamp): string
    {
        return sprintf('t=%d,v1=%s', $timestamp, hash_hmac('sha256', $timestamp . '.' . $payload, $secret));
    }

    /**
     * @throws InvalidWebhookException
     */
    public static function verify(string $payload, ?string $header, string $secret, int $now, int $tolerance = self::TOLERANCE_SECONDS): void
    {
        if ($secret === '') {
            throw new InvalidWebhookException('Webhook secret is not configured.');
        }
        if ($header === null || $header === '') {
            throw new InvalidWebhookException('Missing signature header.');
        }
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int)$value;
            } elseif ($key === 'v1') {
                $signatures[] = $value;
            }
        }
        if ($timestamp === null || $signatures === []) {
            throw new InvalidWebhookException('Malformed signature header.');
        }
        if (abs($now - $timestamp) > $tolerance) {
            throw new InvalidWebhookException('Signature timestamp is outside the tolerance window.');
        }
        $expected = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return;
            }
        }
        throw new InvalidWebhookException('Signature mismatch.');
    }
}
