<?php

declare(strict_types=1);

namespace ClientLoop\Whmcs\Tests;

use ClientLoop\Whmcs\PaymentCheck;
use ClientLoop\Whmcs\PaymentVerdict;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PaymentCheckTest extends TestCase
{
    private const EXPECTED = ['orgId' => 'org1', 'sessionId' => 's1', 'amount' => '25.00', 'currency' => 'USD'];

    private function payment(array $overrides = []): array
    {
        return $overrides + [
            'id' => 'p1',
            'orgId' => 'org1',
            'status' => 'Completed',
            'amount' => '25.00',
            'currency' => 'USD',
            'paymentSessionId' => 's1',
            'paymentMethodId' => null,
        ];
    }

    public static function statuses(): array
    {
        return [
            ['Completed', PaymentVerdict::Paid],
            ['Finalized', PaymentVerdict::Paid],
            ['Pending', PaymentVerdict::Pending],
            ['Canceled', PaymentVerdict::Canceled],
            ['SomethingNew', PaymentVerdict::Mismatch],
        ];
    }

    #[DataProvider('statuses')]
    public function testAMatchingPaymentIsJudgedByItsStatus(string $status, PaymentVerdict $verdict): void
    {
        self::assertSame($verdict, PaymentCheck::assess($this->payment(['status' => $status]), self::EXPECTED)['verdict']);
    }

    public static function mismatches(): array
    {
        return [
            'another organization' => [['orgId' => 'org2'], 'organization'],
            'another session' => [['paymentSessionId' => 's2'], 'session'],
            'no session' => [['paymentSessionId' => null], 'session'],
            'another amount' => [['amount' => '2.50'], 'amount'],
            'unreadable amount' => [['amount' => 'lots'], 'amount'],
            'another currency' => [['currency' => 'CAD'], 'currency'],
        ];
    }

    #[DataProvider('mismatches')]
    public function testACompletedPaymentThatDoesNotMatchIsNeverPaid(array $overrides, string $reason): void
    {
        $result = PaymentCheck::assess($this->payment($overrides), self::EXPECTED);

        self::assertSame(PaymentVerdict::Mismatch, $result['verdict']);
        self::assertStringContainsString($reason, (string) $result['reason']);
    }

    public function testAStoredMethodChargeIsMatchedByItsMethod(): void
    {
        $expected = ['orgId' => 'org1', 'paymentMethodId' => 'pmd1', 'amount' => 25, 'currency' => 'usd'];

        self::assertSame(
            PaymentVerdict::Pending,
            PaymentCheck::assess($this->payment(['status' => 'Pending', 'paymentSessionId' => null, 'paymentMethodId' => 'pmd1']), $expected)['verdict'],
        );
        self::assertSame(
            PaymentVerdict::Mismatch,
            PaymentCheck::assess($this->payment(['paymentMethodId' => 'pmd2']), $expected)['verdict'],
        );
    }

    public function testNothingToMatchOnIsAProgrammingError(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PaymentCheck::assess($this->payment(), ['orgId' => 'org1', 'amount' => '25.00', 'currency' => 'USD']);
    }
}
