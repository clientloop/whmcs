<?php

declare(strict_types=1);

namespace ClientLoop\Whmcs\Tests;

use ClientLoop\Whmcs\AttemptOutcome;
use ClientLoop\Whmcs\ChargeDecision;
use ClientLoop\Whmcs\ChargePolicy;
use ClientLoop\Whmcs\GraphException;
use PHPUnit\Framework\TestCase;

final class ChargePolicyTest extends TestCase
{
    private const FINGERPRINT = 'pmd1|1000|USD';

    private function decide(?array $last, string $fingerprint = self::FINGERPRINT): ChargeDecision
    {
        return ChargePolicy::decide($last, $fingerprint, static fn () => 'new-key');
    }

    private function attempt(AttemptOutcome $outcome, string $fingerprint = self::FINGERPRINT): array
    {
        return ['key' => 'old-key', 'fingerprint' => $fingerprint, 'outcome' => $outcome, 'paymentId' => 'p1'];
    }

    public function testAFirstAttemptGetsANewKey(): void
    {
        $decision = $this->decide(null);

        self::assertSame(ChargeDecision::CHARGE, $decision->action);
        self::assertSame('new-key', $decision->idempotencyKey);
    }

    public function testAnUnansweredAttemptIsRepeatedUnderItsOwnKey(): void
    {
        $decision = $this->decide($this->attempt(AttemptOutcome::Unknown));

        self::assertSame(ChargeDecision::CHARGE, $decision->action);
        self::assertSame('old-key', $decision->idempotencyKey);
    }

    public function testAnUnansweredAttemptBlocksADifferentCharge(): void
    {
        $decision = $this->decide($this->attempt(AttemptOutcome::Unknown), 'pmd2|1000|USD');

        self::assertSame(ChargeDecision::BLOCKED, $decision->action);
        self::assertNull($decision->idempotencyKey);
    }

    public function testARefusalIsRetriedUnderANewKey(): void
    {
        self::assertSame('new-key', $this->decide($this->attempt(AttemptOutcome::Refused))->idempotencyKey);
        self::assertSame('new-key', $this->decide($this->attempt(AttemptOutcome::Failed))->idempotencyKey);
        self::assertSame('new-key', $this->decide($this->attempt(AttemptOutcome::Canceled))->idempotencyKey);
    }

    public function testAnAcceptedChargeIsNotTakenAgain(): void
    {
        $decision = $this->decide($this->attempt(AttemptOutcome::Accepted), 'pmd2|2000|USD');

        self::assertSame(ChargeDecision::ALREADY_ACCEPTED, $decision->action);
        self::assertSame('p1', $decision->paymentId);
    }

    public function testTheFingerprintIgnoresHowTheAmountIsWritten(): void
    {
        self::assertSame(ChargePolicy::fingerprint('pmd1', '10', 'usd'), ChargePolicy::fingerprint('pmd1', '10.00', 'USD'));
        self::assertNotSame(ChargePolicy::fingerprint('pmd1', '10.00', 'USD'), ChargePolicy::fingerprint('pmd1', '10.01', 'USD'));
    }

    public function testKeysAreUniquePerAttempt(): void
    {
        $a = ChargePolicy::newKey(42);
        self::assertStringStartsWith('whmcs-42-', $a);
        self::assertNotSame($a, ChargePolicy::newKey(42));
    }

    public function testOnlyARejectionBeforeChargingCountsAsFailed(): void
    {
        self::assertSame(AttemptOutcome::Failed, ChargePolicy::outcomeOfFailure(new GraphException('x', 'VALIDATION_ERROR')));
        self::assertSame(AttemptOutcome::Unknown, ChargePolicy::outcomeOfFailure(new GraphException('x', 'CONFLICT')));
        self::assertSame(AttemptOutcome::Unknown, ChargePolicy::outcomeOfFailure(new GraphException('x', 'INTERNAL_SERVER_ERROR')));
        self::assertSame(AttemptOutcome::Unknown, ChargePolicy::outcomeOfFailure(new GraphException('timed out')));
    }
}
