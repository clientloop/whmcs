<?php

declare(strict_types=1);

namespace ClientLoop\Whmcs\Runtime;

use ClientLoop\Whmcs\AttemptOutcome;
use ClientLoop\Whmcs\ChargeDecision;
use ClientLoop\Whmcs\ChargePolicy;
use ClientLoop\Whmcs\GraphException;
use ClientLoop\Whmcs\Money;
use ClientLoop\Whmcs\PaymentCheck;
use ClientLoop\Whmcs\PaymentVerdict;
use WHMCS\Database\Capsule;

/** Charges and refunds made with no customer present. */
final class Charges
{
    public const CURRENCY = 'USD';

    // A webhook can arrive before the charge request that caused it returns.
    private const IN_FLIGHT_SECONDS = 300;

    /**
     * @param array<string, mixed> $params what WHMCS passes to `_capture`
     * @return array{status: string, transid?: string, rawdata: mixed, declinereason?: string}
     */
    public static function capture(Module $module, array $params): array
    {
        return self::locked(
            'charge',
            (int) $params['invoiceid'],
            static fn (): array => self::captureLocked($module, $params),
            self::declined('Another charge for this invoice is in progress.'),
        );
    }

    /**
     * @param array<string, mixed> $params what WHMCS passes to `_refund`
     * @return array{status: string, transid?: string, rawdata: mixed}
     */
    public static function refund(Module $module, array $params): array
    {
        return self::locked(
            'refund',
            (int) $params['invoiceid'],
            static fn (): array => self::refundLocked($module, $params),
            ['status' => 'error', 'rawdata' => 'Another refund for this invoice is in progress.'],
        );
    }

    /**
     * Runs one charge or refund per invoice at a time. The cron and an admin
     * can act on the same invoice together, and each would otherwise read the
     * same last attempt and send its own request.
     *
     * @param callable(): array<string, mixed> $work
     * @param array<string, mixed> $busy what to answer when another request holds the invoice
     * @return array<string, mixed>
     */
    private static function locked(string $kind, int $invoiceId, callable $work, array $busy): array
    {
        $connection = Capsule::connection();
        // Lock names are shared by every database on the server.
        $name = 'clientloop:' . md5($connection->getDatabaseName() . '|' . $kind . '|' . $invoiceId);
        $lock = $connection->selectOne('SELECT GET_LOCK(?, 0) AS held', [$name]);
        if ((int) ($lock->held ?? 0) !== 1) {
            return $busy;
        }
        try {
            return $work();
        } finally {
            $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$name]);
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array{status: string, transid?: string, rawdata: mixed, declinereason?: string}
     */
    private static function captureLocked(Module $module, array $params): array
    {
        $invoiceId = (int) $params['invoiceid'];
        $methodId = (string) ($params['gatewayid'] ?? '');
        $amount = Money::format($params['amount']);
        $currency = (string) $params['currency'];
        if ($methodId === '') {
            return self::declined('No stored payment method.');
        }
        if ($currency !== self::CURRENCY) {
            return self::declined('ClientLoop Payments accepts invoices in USD only.');
        }
        $fingerprint = ChargePolicy::fingerprint($methodId, $amount, $currency);
        $expected = ['orgId' => $module->orgId, 'amount' => $amount, 'currency' => $currency, 'paymentMethodId' => $methodId];

        $last = self::lastAttempt($module, 'charge', $invoiceId);
        if ($last !== null && $last->outcome === AttemptOutcome::Accepted->value && $last->payment_id !== null) {
            // An earlier charge for this invoice went through. Charge again only
            // if ClientLoop now says that payment was cancelled.
            $payment = $module->graph->payment($last->payment_id);
            $verdict = PaymentCheck::assess($payment ?? [], ['orgId' => $module->orgId, 'amount' => $last->amount, 'currency' => $currency, 'paymentMethodId' => (string) $last->payment_method_id])['verdict'];
            if ($verdict === PaymentVerdict::Canceled) {
                self::setOutcome($last->id, AttemptOutcome::Canceled, $last->payment_id);
                $last = null;
            } else {
                return self::result($verdict, $payment, 'An earlier charge for this invoice was accepted.');
            }
        }

        $decision = ChargePolicy::decide(
            $last === null ? null : [
                'key' => $last->idempotency_key,
                'fingerprint' => $last->fingerprint,
                'outcome' => AttemptOutcome::from($last->outcome),
                'paymentId' => $last->payment_id,
            ],
            $fingerprint,
            static fn (): string => ChargePolicy::newKey($invoiceId),
        );
        if ($decision->action !== ChargeDecision::CHARGE) {
            return self::declined(
                'An earlier charge for this invoice has an unknown outcome and the amount or payment method has since changed. '
                . 'Check the payment in ClientLoop before charging again.',
            );
        }

        $attemptId = self::recordAttempt($module, 'charge', $invoiceId, $decision->idempotencyKey, $fingerprint, $amount, $methodId);
        try {
            $charge = $module->graph->chargePaymentMethod([
                'orgId' => $module->orgId,
                'paymentMethodId' => $methodId,
                'amount' => $amount,
                'currency' => $currency,
                'recurringProcessingModel' => 'UnscheduledCardOnFile',
                'transactionRef' => 'Invoice ' . $invoiceId,
                'idempotencyKey' => $decision->idempotencyKey,
            ]);
        } catch (GraphException $e) {
            self::setOutcome($attemptId, ChargePolicy::outcomeOfFailure($e));
            return self::declined($e->getMessage(), ['error' => $e->getMessage(), 'code' => $e->errorCode]);
        }

        $payment = $charge['payment'];
        if (!$charge['success'] || $payment === null) {
            self::setOutcome($attemptId, AttemptOutcome::Refused, $payment['id'] ?? null);
            return self::declined($charge['message'] ?? 'The charge was refused.', $charge);
        }
        self::setOutcome($attemptId, AttemptOutcome::Accepted, (string) $payment['id']);

        return self::result(PaymentCheck::assess($payment, $expected)['verdict'], $payment, $charge['message']);
    }

    /**
     * @param array<string, mixed> $params
     * @return array{status: string, transid?: string, rawdata: mixed}
     */
    private static function refundLocked(Module $module, array $params): array
    {
        $invoiceId = (int) $params['invoiceid'];
        $paymentId = (string) $params['transid'];
        $amount = Money::format($params['amount']);
        $fingerprint = $paymentId . '|' . Money::toCents($amount);

        // Two equal part refunds of one payment are legitimate, so only an
        // attempt whose outcome is unknown is repeated under its old key. It is
        // looked for among all attempts: a different refund made since must not
        // hide it.
        $open = Capsule::table(Schema::ATTEMPTS)
            ->where('environment', $module->environment->name)
            ->where('org_id', $module->orgId)
            ->where('kind', 'refund')
            ->where('invoice_id', $invoiceId)
            ->where('outcome', AttemptOutcome::Unknown->value)
            ->where('fingerprint', $fingerprint)
            ->orderBy('id', 'desc')
            ->first();
        $key = $open !== null ? $open->idempotency_key : ChargePolicy::newKey($invoiceId);
        $attemptId = $open !== null ? (int) $open->id : self::recordAttempt($module, 'refund', $invoiceId, $key, $fingerprint, $amount, null, $paymentId);

        try {
            $refund = $module->graph->refundPayment($paymentId, $amount, $key, $key);
        } catch (GraphException $e) {
            self::setOutcome($attemptId, ChargePolicy::outcomeOfFailure($e));
            return ['status' => 'error', 'rawdata' => ['error' => $e->getMessage(), 'code' => $e->errorCode]];
        }
        $status = (string) ($refund['status'] ?? '');
        if ($status === 'FAILED') {
            self::setOutcome($attemptId, AttemptOutcome::Refused);
            return ['status' => 'declined', 'rawdata' => $refund];
        }
        if ($status !== 'RECEIVED' && $status !== 'COMPLETED') {
            // REQUESTED means ClientLoop does not know whether the refund went
            // through. The attempt stays unknown, so a retry reuses its key.
            return ['status' => 'error', 'rawdata' => $refund];
        }
        self::setOutcome($attemptId, AttemptOutcome::Accepted);
        Capsule::table(Schema::ATTEMPTS)->where('id', $attemptId)->update(['reference' => (string) $refund['id']]);

        return ['status' => 'success', 'transid' => (string) $refund['id'], 'rawdata' => $refund];
    }

    /** The charge attempt that produced a payment, if this install made it. */
    public static function attemptForPayment(Module $module, string $paymentId): ?object
    {
        return Capsule::table(Schema::ATTEMPTS)
            ->where('environment', $module->environment->name)
            ->where('org_id', $module->orgId)
            ->where('kind', 'charge')
            ->where('payment_id', $paymentId)
            ->first();
    }

    /**
     * True while a charge this install sent for the same stored method has
     * not been answered, so the payment may be that charge's.
     *
     * @param array<string, mixed> $payment
     */
    public static function hasUnansweredCharge(Module $module, array $payment): bool
    {
        $methodId = (string) ($payment['paymentMethodId'] ?? '');
        if ($methodId === '') {
            return false;
        }
        return Capsule::table(Schema::ATTEMPTS)
            ->where('environment', $module->environment->name)
            ->where('org_id', $module->orgId)
            ->where('kind', 'charge')
            ->where('outcome', AttemptOutcome::Unknown->value)
            ->whereNull('payment_id')
            ->where('payment_method_id', $methodId)
            ->where('updated_at', '>', date('Y-m-d H:i:s', time() - self::IN_FLIGHT_SECONDS))
            ->exists();
    }

    /**
     * @param array<string, mixed>|null $payment
     * @return array{status: string, transid?: string, rawdata: mixed, declinereason?: string}
     */
    private static function result(PaymentVerdict $verdict, ?array $payment, ?string $message): array
    {
        $raw = ['message' => $message, 'payment' => $payment];
        switch ($verdict) {
            case PaymentVerdict::Paid:
                // WHMCS adds the payment itself on `success`. Claiming it stops a
                // webhook for the same payment adding it a second time.
                if (!Settlement::claim((string) $payment['id'], 0)) {
                    return ['status' => 'pending', 'rawdata' => $raw];
                }
                return ['status' => 'success', 'transid' => (string) $payment['id'], 'fee' => 0, 'rawdata' => $raw];
            case PaymentVerdict::Pending:
                return ['status' => 'pending', 'rawdata' => $raw];
            default:
                return self::declined($message ?? 'The payment did not match the charge.', $raw);
        }
    }

    /** @return array{status: string, rawdata: mixed, declinereason: string} */
    private static function declined(string $reason, mixed $raw = null): array
    {
        return ['status' => 'declined', 'declinereason' => $reason, 'rawdata' => $raw ?? $reason];
    }

    private static function lastAttempt(Module $module, string $kind, int $invoiceId): ?object
    {
        return Capsule::table(Schema::ATTEMPTS)
            ->where('environment', $module->environment->name)
            ->where('org_id', $module->orgId)
            ->where('kind', $kind)
            ->where('invoice_id', $invoiceId)
            ->orderBy('id', 'desc')
            ->first();
    }

    private static function recordAttempt(
        Module $module,
        string $kind,
        int $invoiceId,
        string $key,
        string $fingerprint,
        string $amount,
        ?string $methodId,
        ?string $paymentId = null,
    ): int {
        $existing = Capsule::table(Schema::ATTEMPTS)->where('idempotency_key', $key)->first();
        if ($existing !== null) {
            return (int) $existing->id;
        }
        $now = date('Y-m-d H:i:s');
        // Written before the request, so a crash mid-charge leaves an attempt
        // marked unknown rather than no trace of it.
        return (int) Capsule::table(Schema::ATTEMPTS)->insertGetId([
            'environment' => $module->environment->name,
            'org_id' => $module->orgId,
            'kind' => $kind,
            'invoice_id' => $invoiceId,
            'idempotency_key' => $key,
            'fingerprint' => $fingerprint,
            'amount' => $amount,
            'outcome' => AttemptOutcome::Unknown->value,
            'payment_id' => $paymentId,
            'payment_method_id' => $methodId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private static function setOutcome(int $attemptId, AttemptOutcome $outcome, ?string $paymentId = null): void
    {
        $values = ['outcome' => $outcome->value, 'updated_at' => date('Y-m-d H:i:s')];
        if ($paymentId !== null) {
            $values['payment_id'] = $paymentId;
        }
        Capsule::table(Schema::ATTEMPTS)->where('id', $attemptId)->update($values);
    }
}
