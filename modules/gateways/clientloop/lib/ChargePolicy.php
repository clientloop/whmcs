<?php

declare(strict_types=1);

namespace ClientLoop\Whmcs;

/**
 * Decides whether an invoice may be charged again, and under which
 * idempotency key.
 *
 * WHMCS retries an unpaid invoice on later days and an admin can retry by
 * hand, while ClientLoop answers a repeated key from the first call for ever.
 * So a key is kept only while its outcome is unknown.
 */
final class ChargePolicy
{
    /**
     * @param array{key: string, fingerprint: string, outcome: AttemptOutcome, paymentId?: ?string}|null $lastAttempt
     *        the most recent attempt for the invoice, if any
     * @param callable(): string $newKey
     */
    public static function decide(?array $lastAttempt, string $fingerprint, callable $newKey): ChargeDecision
    {
        if ($lastAttempt === null) {
            return ChargeDecision::charge($newKey());
        }

        switch ($lastAttempt['outcome']) {
            case AttemptOutcome::Accepted:
                // A bank debit stays pending for days. Charging again in that
                // time would take the money twice.
                return ChargeDecision::alreadyAccepted($lastAttempt['paymentId'] ?? null);
            case AttemptOutcome::Unknown:
                // ClientLoop refuses a key reused for a different charge, and a
                // fresh key could charge on top of the one that may have gone
                // through. Someone has to look.
                return $lastAttempt['fingerprint'] === $fingerprint
                    ? ChargeDecision::charge($lastAttempt['key'])
                    : ChargeDecision::blocked();
            default:
                return ChargeDecision::charge($newKey());
        }
    }

    public static function fingerprint(string $paymentMethodId, string|int|float $amount, string $currency): string
    {
        return $paymentMethodId . '|' . Money::toCents($amount) . '|' . strtoupper($currency);
    }

    public static function newKey(int $invoiceId): string
    {
        // Random, because two WHMCS installs on one organization can share an
        // invoice number and a key is unique per organization.
        return 'whmcs-' . $invoiceId . '-' . bin2hex(random_bytes(12));
    }

    public static function outcomeOfFailure(GraphException $e): AttemptOutcome
    {
        return $e->nothingHappened() ? AttemptOutcome::Failed : AttemptOutcome::Unknown;
    }
}
