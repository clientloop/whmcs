<?php

declare(strict_types=1);

namespace ClientLoop\Whmcs\Runtime;

use ClientLoop\Whmcs\PaymentVerdict;
use ClientLoop\Whmcs\WebhookSignature;
use RuntimeException;
use WHMCS\Database\Capsule;

final class Webhook
{
    /**
     * @param array<string, string> $headers lower-cased names
     * @return int the HTTP status to answer with
     */
    public static function handle(Module $module, string $rawBody, array $headers): int
    {
        $valid = WebhookSignature::isValid(
            $rawBody,
            $headers['cl-signature'] ?? '',
            $headers['cl-timestamp'] ?? '',
            $module->webhookSecrets,
        );
        if (!$valid) {
            return 401;
        }
        $event = json_decode($rawBody, true);
        if (!is_array($event) || empty($event['eventId']) || empty($event['type'])) {
            return 400;
        }
        $eventId = (string) $event['eventId'];
        if (Capsule::table(Schema::EVENTS)->where('event_id', $eventId)->exists()) {
            return 200;
        }

        if ($event['type'] === 'payment.status.changed.v1' && !empty($event['paymentId'])) {
            self::paymentChanged($module, (string) $event['paymentId'], $event);
        } else {
            // Refunds, chargebacks and bank returns are for the merchant to act on.
            $module->log('Webhook: ' . $event['type'], $event);
        }

        // Recorded last: a failure above answers with an error and ClientLoop
        // delivers the event again.
        $now = date('Y-m-d H:i:s');
        Capsule::table(Schema::EVENTS)->insertOrIgnore([
            'event_id' => $eventId,
            'type' => (string) $event['type'],
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return 200;
    }

    /** @param array<string, mixed> $event */
    private static function paymentChanged(Module $module, string $paymentId, array $event): void
    {
        // The event only names the payment. What is applied comes from reading it.
        $payment = $module->graph->payment($paymentId);
        if ($payment === null) {
            // Thrown so the delivery is answered with an error and sent again.
            throw new RuntimeException('Payment ' . $paymentId . ' could not be read.');
        }

        $attempt = Charges::attemptForPayment($module, $paymentId);
        if ($attempt !== null) {
            $verdict = Settlement::applyToInvoice(
                $module,
                $payment,
                (int) $attempt->invoice_id,
                $attempt->amount,
                Charges::CURRENCY,
                ['paymentMethodId' => (string) $attempt->payment_method_id],
            );
            self::noteCanceled($module, $verdict, (int) $attempt->invoice_id, $event);
            return;
        }

        $sessionId = (string) ($payment['paymentSessionId'] ?? '');
        if ($sessionId !== '') {
            // The session finds the invoice. The payment applied is the one
            // this event names, which need not be the one the session reports.
            $result = Settlement::settleSession($module, $sessionId, 0, $paymentId);
            if ($result['row'] !== null) {
                self::noteCanceled($module, $result['verdict'], (int) $result['row']->invoice_id, $event);
                if ($result['methodError'] !== null) {
                    throw $result['methodError'];
                }
                return;
            }
        }
        if (Charges::hasUnansweredCharge($module, $payment)) {
            throw new RuntimeException('Payment ' . $paymentId . ' may belong to a charge that has not been answered yet.');
        }
        $module->log('Webhook for a payment this WHMCS did not start', $event);
    }

    /** @param array<string, mixed> $event */
    private static function noteCanceled(Module $module, ?PaymentVerdict $verdict, int $invoiceId, array $event): void
    {
        if ($verdict !== PaymentVerdict::Canceled) {
            return;
        }
        $applied = Capsule::table(Schema::APPLIED)->where('payment_id', (string) $event['paymentId'])->exists();
        if ($applied) {
            $module->log('Payment canceled after it was applied to invoice ' . $invoiceId . '. Review the invoice.', $event);
        }
    }
}
