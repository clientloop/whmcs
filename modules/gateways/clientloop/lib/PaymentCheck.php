<?php

declare(strict_types=1);

namespace ClientLoop\Whmcs;

use InvalidArgumentException;

final class PaymentCheck
{
    /**
     * Compares ClientLoop's record of a payment with what this install
     * expected, before anything is applied to an invoice.
     *
     * @param array<string, mixed> $payment as read from the graph
     * @param array{orgId: string, amount: string|int|float, currency: string, sessionId?: ?string, paymentMethodId?: ?string} $expected
     * @return array{verdict: PaymentVerdict, reason: ?string}
     */
    public static function assess(array $payment, array $expected): array
    {
        $mismatch = self::mismatch($payment, $expected);
        if ($mismatch !== null) {
            return ['verdict' => PaymentVerdict::Mismatch, 'reason' => $mismatch];
        }

        $verdict = match ($payment['status'] ?? null) {
            'Completed', 'Finalized' => PaymentVerdict::Paid,
            'Pending' => PaymentVerdict::Pending,
            'Canceled' => PaymentVerdict::Canceled,
            default => PaymentVerdict::Mismatch,
        };
        return [
            'verdict' => $verdict,
            'reason' => $verdict === PaymentVerdict::Mismatch ? 'unrecognised payment status' : null,
        ];
    }

    /**
     * @param array<string, mixed> $payment
     * @param array<string, mixed> $expected
     */
    private static function mismatch(array $payment, array $expected): ?string
    {
        if (($payment['orgId'] ?? null) !== $expected['orgId']) {
            return 'payment belongs to another organization';
        }
        // The invoice number is not compared: another install on the same
        // organization can have the same one. The session or stored method this
        // install recorded is what ties a payment to it.
        $sessionId = $expected['sessionId'] ?? null;
        $methodId = $expected['paymentMethodId'] ?? null;
        if ($sessionId === null && $methodId === null) {
            throw new InvalidArgumentException('A session or payment method is needed to match a payment.');
        }
        if ($sessionId !== null && ($payment['paymentSessionId'] ?? null) !== $sessionId) {
            return 'payment is not linked to the expected session';
        }
        if ($methodId !== null && ($payment['paymentMethodId'] ?? null) !== $methodId) {
            return 'payment was not taken from the expected payment method';
        }
        if (strtoupper((string) ($payment['currency'] ?? '')) !== strtoupper($expected['currency'])) {
            return 'payment currency does not match';
        }
        try {
            $sameAmount = Money::equals((string) ($payment['amount'] ?? ''), $expected['amount']);
        } catch (InvalidArgumentException) {
            $sameAmount = false;
        }
        return $sameAmount ? null : 'payment amount does not match';
    }
}
