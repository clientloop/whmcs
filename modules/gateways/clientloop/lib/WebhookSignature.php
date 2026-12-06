<?php

declare(strict_types=1);

namespace ClientLoop\Whmcs;

final class WebhookSignature
{
    /**
     * @param string $rawBody the request body exactly as received
     * @param list<string> $signingSecrets the current secret, and the previous one during a rotation
     */
    public static function isValid(string $rawBody, string $signature, string $timestamp, array $signingSecrets): bool
    {
        if ($signature === '' || $timestamp === '') {
            return false;
        }
        // The timestamp is not checked for age: deliveries are retried for
        // days, so an old one is still genuine.
        $valid = false;
        foreach ($signingSecrets as $secret) {
            if ($secret === '') {
                continue;
            }
            $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
            $valid = hash_equals($expected, $signature) || $valid;
        }
        return $valid;
    }
}
