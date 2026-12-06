<?php

declare(strict_types=1);

namespace ClientLoop\Whmcs\Tests;

use ClientLoop\Whmcs\Redactor;
use PHPUnit\Framework\TestCase;

final class RedactorTest extends TestCase
{
    public function testRemovesSecretsByKeyValueAndShape(): void
    {
        $clean = Redactor::clean([
            'apiKey' => 'ak_abcdefgh12345678',
            'headers' => ['Authorization' => 'Bearer something'],
            'note' => 'sent custom-secret-value with whsec_abcdefgh12345678',
            'input' => ['orgId' => 'org1', 'amount' => '5.00'],
        ], ['custom-secret-value', '']);

        self::assertSame('[removed]', $clean['apiKey']);
        self::assertSame('[removed]', $clean['headers']['Authorization']);
        self::assertSame('sent [removed] with [removed]', $clean['note']);
        self::assertSame(['orgId' => 'org1', 'amount' => '5.00'], $clean['input']);
    }

    public function testLeavesOtherValuesAlone(): void
    {
        self::assertSame(['count' => 3, 'ok' => true, 'none' => null], Redactor::clean(['count' => 3, 'ok' => true, 'none' => null]));
    }
}
