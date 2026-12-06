<?php

declare(strict_types=1);

namespace ClientLoop\Whmcs\Runtime;

use ClientLoop\Whmcs\PaymentCheck;
use ClientLoop\Whmcs\PaymentVerdict;
use RuntimeException;
use Throwable;
use WHMCS\Database\Capsule;

/**
 * Brings WHMCS up to date with what ClientLoop recorded for a session.
 *
 * It runs from the customer's return and from webhooks, in either order and
 * more than once, so every step is safe to repeat.
 */
final class Settlement
{
    // Between claiming a payment and WHMCS recording it there are only a few
    // statements. A claim older than this with no transaction was interrupted.
    private const STALE_CLAIM_SECONDS = 60;

    /**
     * @param int $waitSeconds how long to wait for ClientLoop to record a result the browser has already seen
     * @param string|null $paymentId the payment to apply, when a webhook named one. Otherwise the session's.
     * @return array{row: ?object, verdict: ?PaymentVerdict, methodError: ?Throwable}
     */
    public static function settleSession(Module $module, string $sessionId, int $waitSeconds = 0, ?string $paymentId = null): array
    {
        $row = Capsule::table(Schema::SESSIONS)
            ->where('environment', $module->environment->name)
            ->where('org_id', $module->orgId)
            ->where('session_id', $sessionId)
            ->first();
        if ($row === null) {
            return ['row' => null, 'verdict' => null, 'methodError' => null];
        }

        $session = $module->graph->paymentSession($sessionId);
        for ($waited = 0; $waited < $waitSeconds && !self::hasResult($session); $waited++) {
            sleep(1);
            $session = $module->graph->paymentSession($sessionId);
        }
        $settled = $session !== null && ($session['orgId'] ?? null) === $module->orgId && self::hasResult($session);
        if (!$settled && $paymentId === null) {
            return ['row' => $row, 'verdict' => null, 'methodError' => null];
        }
        $paymentId ??= $session['paymentId'] ?? null;

        $verdict = null;
        if (!empty($paymentId)) {
            $verdict = self::applyPayment($module, $row, $paymentId);
        } elseif ($row->invoice_id === null) {
            self::touch($row, ['state' => 'done']);
        }

        // After the payment, so a failure here cannot hold the payment back.
        $methodError = null;
        if ($settled && !empty($session['paymentMethodId']) && ($session['storePaymentMethodResult'] ?? null) === 'Stored') {
            try {
                self::savePayMethod($module, $row, $session['paymentMethodId']);
            } catch (Throwable $e) {
                $methodError = $e;
            }
        }
        return ['row' => $row, 'verdict' => $verdict, 'methodError' => $methodError];
    }

    /** Applies a payment made through a session to its invoice, once. */
    public static function applyPayment(Module $module, object $row, string $paymentId): PaymentVerdict
    {
        if ($row->invoice_id === null) {
            $module->log('Not applied: the session has no invoice', ['sessionId' => $row->session_id, 'paymentId' => $paymentId]);
            return PaymentVerdict::Mismatch;
        }
        $verdict = self::applyToInvoice(
            $module,
            $module->graph->payment($paymentId),
            (int) $row->invoice_id,
            $row->amount,
            $row->currency,
            ['sessionId' => $row->session_id],
        );
        if ($verdict === PaymentVerdict::Paid) {
            self::touch($row, ['payment_id' => $paymentId, 'state' => 'done']);
        } elseif ($verdict !== PaymentVerdict::Mismatch && $row->state !== 'done') {
            // An event for another payment must not undo a session already paid.
            $state = $verdict === PaymentVerdict::Canceled ? 'failed' : $row->state;
            self::touch($row, ['payment_id' => $paymentId, 'state' => $state]);
        }
        return $verdict;
    }

    /**
     * Checks ClientLoop's record of a payment against what this install
     * expected, and adds it to the invoice if it is paid and not yet added.
     *
     * @param array<string, mixed>|null $payment
     * @param array{sessionId?: string, paymentMethodId?: string} $match how the payment is tied to this install
     */
    public static function applyToInvoice(
        Module $module,
        ?array $payment,
        int $invoiceId,
        string $amount,
        string $currency,
        array $match,
    ): PaymentVerdict {
        $check = PaymentCheck::assess($payment ?? [], [
            'orgId' => $module->orgId,
            'amount' => $amount,
            'currency' => $currency,
        ] + $match);
        $verdict = $check['verdict'];
        $context = ['invoiceId' => $invoiceId, 'payment' => $payment] + $match;

        if ($verdict === PaymentVerdict::Mismatch) {
            $module->log('Not applied: ' . $check['reason'], $context);
        } elseif ($verdict === PaymentVerdict::Paid) {
            $paymentId = (string) $payment['id'];
            if (self::claim($paymentId, $invoiceId) || self::takeOver($paymentId, $invoiceId)) {
                try {
                    addInvoicePayment($invoiceId, $paymentId, $amount, 0, Module::NAME);
                } catch (Throwable $e) {
                    self::release($paymentId);
                    throw $e;
                }
                $module->log('Success', $context);
            }
        } else {
            $module->log($verdict === PaymentVerdict::Pending ? 'Pending' : 'Canceled', $context);
        }
        return $verdict;
    }

    public static function release(string $paymentId): void
    {
        Capsule::table(Schema::APPLIED)->where('payment_id', $paymentId)->delete();
    }

    /** True for exactly one caller per payment, however many arrive together. */
    public static function claim(string $paymentId, int $invoiceId): bool
    {
        $now = date('Y-m-d H:i:s');
        return Capsule::table(Schema::APPLIED)->insertOrIgnore([
            'payment_id' => $paymentId,
            'invoice_id' => $invoiceId,
            'created_at' => $now,
            'updated_at' => $now,
        ]) === 1;
    }

    /**
     * Decides what an existing claim means. Usually the payment is already in
     * WHMCS. If the request that claimed it stopped before WHMCS recorded it,
     * the claim is taken over so the payment is not lost.
     *
     * @throws RuntimeException while another request may still be applying it
     */
    private static function takeOver(string $paymentId, int $invoiceId): bool
    {
        for ($waited = 0; ; $waited++) {
            $recorded = Capsule::table('tblaccounts')
                ->where('transid', $paymentId)
                ->where('gateway', Module::NAME)
                ->exists();
            if ($recorded) {
                return false;
            }
            $claim = Capsule::table(Schema::APPLIED)->where('payment_id', $paymentId)->first();
            if ($claim === null) {
                return self::claim($paymentId, $invoiceId);
            }
            if (strtotime((string) $claim->updated_at) <= time() - self::STALE_CLAIM_SECONDS) {
                return Capsule::table(Schema::APPLIED)
                    ->where('id', $claim->id)
                    ->where('updated_at', $claim->updated_at)
                    ->update(['invoice_id' => $invoiceId, 'updated_at' => date('Y-m-d H:i:s')]) === 1;
            }
            if ($waited >= 3) {
                throw new RuntimeException('Payment ' . $paymentId . ' is being applied by another request.');
            }
            sleep(1);
        }
    }

    private static function savePayMethod(Module $module, object $row, string $paymentMethodId): void
    {
        $claimed = Capsule::table(Schema::SESSIONS)
            ->where('id', $row->id)
            ->whereNull('payment_method_id')
            ->update(['payment_method_id' => $paymentMethodId, 'updated_at' => date('Y-m-d H:i:s')]);
        if ($claimed !== 1) {
            return;
        }
        try {
            $method = $module->graph->paymentMethod($paymentMethodId);
            $card = $method['card'] ?? null;
            $bank = $method['bankAccount'] ?? null;
            if ($card !== null) {
                $brand = (string) ($card['brand'] ?? 'Card');
                $last4 = (string) ($card['last4'] ?? '');
                $expiry = sprintf('%02d%02d', (int) $card['expirationMonth'], (int) $card['expirationYear'] % 100);
                $description = trim($brand . ' ending ' . $last4);
            } elseif ($bank !== null) {
                // WHMCS lets a module hold cards or bank accounts, not both, so a
                // bank account is kept as a card that does not expire.
                $brand = 'Bank Account';
                $last4 = (string) ($bank['last4'] ?? '');
                $expiry = '1299';
                $description = trim(($bank['institutionName'] ?? 'Bank account') . ' ending ' . $last4);
            } else {
                throw new RuntimeException('Stored payment method has no card or bank account details.');
            }
            createCardPayMethod(
                (int) $row->client_id,
                Module::NAME,
                $last4,
                $expiry,
                $brand,
                null,
                null,
                $paymentMethodId,
                'billing',
                $description,
            );
        } catch (Throwable $e) {
            Capsule::table(Schema::SESSIONS)->where('id', $row->id)->update(['payment_method_id' => null]);
            $module->log('Payment method not saved: ' . $e->getMessage(), ['sessionId' => $row->session_id]);
            throw $e;
        }
    }

    /** @param array<string, mixed>|null $session */
    private static function hasResult(?array $session): bool
    {
        if ($session === null) {
            return false;
        }
        return !empty($session['paymentId'])
            || !in_array($session['storePaymentMethodResult'] ?? 'NotAttempted', ['NotAttempted', null], true);
    }

    /** @param array<string, mixed> $values */
    private static function touch(object $row, array $values): void
    {
        Capsule::table(Schema::SESSIONS)
            ->where('id', $row->id)
            ->update($values + ['updated_at' => date('Y-m-d H:i:s')]);
    }
}
