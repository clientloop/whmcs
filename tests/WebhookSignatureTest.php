<?php

declare(strict_types=1);

namespace ClientLoop\Whmcs\Tests;

use ClientLoop\Whmcs\WebhookSignature;
use PHPUnit\Framework\TestCase;

final class WebhookSignatureTest extends TestCase
{
    private const BODY = '{"eventId":"e1","type":"payment.status.changed.v1"}';
    private const TIMESTAMP = '1790000000';

    private function sign(string $secret, string $body = self::BODY): string
    {
        return hash_hmac('sha256', self::TIMESTAMP . '.' . $body, $secret);
    }

    public function testAcceptsADeliverySignedWithTheSecret(): void
    {
        self::assertTrue(WebhookSignature::isValid(self::BODY, $this->sign('whsec_a'), self::TIMESTAMP, ['whsec_a']));
    }

    public function testAcceptsThePreviousSecretDuringARotation(): void
    {
        self::assertTrue(WebhookSignature::isValid(self::BODY, $this->sign('whsec_old'), self::TIMESTAMP, ['whsec_new', 'whsec_old']));
    }

    public function testRejectsAnotherSecret(): void
    {
        self::assertFalse(WebhookSignature::isValid(self::BODY, $this->sign('whsec_b'), self::TIMESTAMP, ['whsec_a']));
    }

    public function testRejectsAChangedBody(): void
    {
        self::assertFalse(WebhookSignature::isValid(self::BODY . ' ', $this->sign('whsec_a'), self::TIMESTAMP, ['whsec_a']));
    }

    public function testRejectsAChangedTimestamp(): void
    {
        self::assertFalse(WebhookSignature::isValid(self::BODY, $this->sign('whsec_a'), '1790000001', ['whsec_a']));
    }

    public function testRejectsMissingHeaders(): void
    {
        self::assertFalse(WebhookSignature::isValid(self::BODY, '', self::TIMESTAMP, ['whsec_a']));
        self::assertFalse(WebhookSignature::isValid(self::BODY, $this->sign('whsec_a'), '', ['whsec_a']));
    }

    public function testAnUnsetSecretAcceptsNothing(): void
    {
        self::assertFalse(WebhookSignature::isValid(self::BODY, $this->sign(''), self::TIMESTAMP, ['', '']));
        self::assertFalse(WebhookSignature::isValid(self::BODY, $this->sign(''), self::TIMESTAMP, []));
    }
}
