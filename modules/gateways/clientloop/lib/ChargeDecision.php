<?php

declare(strict_types=1);

namespace ClientLoop\Whmcs;

final class ChargeDecision
{
    public const CHARGE = 'charge';
    public const ALREADY_ACCEPTED = 'already-accepted';
    public const BLOCKED = 'blocked';

    private function __construct(
        public readonly string $action,
        public readonly ?string $idempotencyKey = null,
        public readonly ?string $paymentId = null,
    ) {
    }

    public static function charge(string $idempotencyKey): self
    {
        return new self(self::CHARGE, $idempotencyKey);
    }

    public static function alreadyAccepted(?string $paymentId): self
    {
        return new self(self::ALREADY_ACCEPTED, null, $paymentId);
    }

    public static function blocked(): self
    {
        return new self(self::BLOCKED);
    }
}
