<?php

declare(strict_types=1);

namespace ClientLoop\Whmcs\Tests;

use ClientLoop\Whmcs\Environment;
use ClientLoop\Whmcs\GraphClient;
use ClientLoop\Whmcs\GraphException;
use ClientLoop\Whmcs\TransportException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class GraphClientTest extends TestCase
{
    private function client(FakeTransport $transport, string $environment = 'stage'): GraphClient
    {
        return new GraphClient(Environment::fromSetting($environment), 'ak_test', $transport);
    }

    public function testSendsTheKeyToTheConfiguredEnvironment(): void
    {
        $transport = FakeTransport::json(['data' => ['payment' => ['id' => 'p1']]]);

        $payment = $this->client($transport)->payment('p1');

        self::assertSame('p1', $payment['id']);
        self::assertSame('https://graph.stage.clientloop.com/', $transport->requests[0]['url']);
        self::assertSame('Bearer ak_test', $transport->requests[0]['headers']['Authorization']);
        self::assertSame(['id' => 'p1'], $transport->requests[0]['body']['variables']);
    }

    public function testProductionUsesTheProductionGraph(): void
    {
        $transport = FakeTransport::json(['data' => ['payment' => null]]);

        self::assertNull($this->client($transport, 'prod')->payment('p1'));
        self::assertSame('https://graph.clientloop.com/', $transport->requests[0]['url']);
    }

    public function testAnUnknownEnvironmentIsRefusedRatherThanSentToProduction(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Environment::fromSetting('live');
    }

    public function testAValidationErrorMeansNothingHappened(): void
    {
        $transport = FakeTransport::json([
            'errors' => [['message' => 'Amount must be greater than zero', 'extensions' => ['code' => 'VALIDATION_ERROR']]],
            'data' => null,
        ], 400);

        try {
            $this->client($transport)->chargePaymentMethod([]);
            self::fail('Expected a GraphException');
        } catch (GraphException $e) {
            self::assertSame('Amount must be greater than zero', $e->getMessage());
            self::assertTrue($e->nothingHappened());
        }
    }

    public function testAConflictLeavesTheOutcomeUnknown(): void
    {
        $transport = FakeTransport::json([
            'errors' => [['message' => 'Still processing', 'extensions' => ['code' => 'CONFLICT']]],
        ]);

        try {
            $this->client($transport)->chargePaymentMethod([]);
            self::fail('Expected a GraphException');
        } catch (GraphException $e) {
            self::assertFalse($e->nothingHappened());
        }
    }

    public function testNoResponseLeavesTheOutcomeUnknown(): void
    {
        $transport = new FakeTransport(new TransportException('Operation timed out'));

        try {
            $this->client($transport)->chargePaymentMethod([]);
            self::fail('Expected a GraphException');
        } catch (GraphException $e) {
            self::assertFalse($e->nothingHappened());
            self::assertStringContainsString('timed out', $e->getMessage());
        }
    }

    public function testABodyThatIsNotGraphQlIsAnError(): void
    {
        $transport = new FakeTransport(['status' => 502, 'body' => '<html>Bad gateway</html>']);

        $this->expectException(GraphException::class);
        $this->expectExceptionMessage('HTTP 502');
        $this->client($transport)->payment('p1');
    }

    public function testARefusedChargeIsAResultNotAnError(): void
    {
        $transport = FakeTransport::json(['data' => ['paymentMethodCharge' => [
            'success' => false,
            'message' => 'Insufficient funds',
            'payment' => null,
        ]]]);

        $result = $this->client($transport)->chargePaymentMethod(['idempotencyKey' => 'k1']);

        self::assertFalse($result['success']);
        self::assertSame('Insufficient funds', $result['message']);
        self::assertNull($result['payment']);
        self::assertSame(['idempotencyKey' => 'k1'], $transport->requests[0]['body']['variables']['input']);
    }

    public function testARefundCarriesItsIdempotencyKey(): void
    {
        $transport = FakeTransport::json(['data' => ['paymentRefund' => ['id' => 'r1', 'status' => 'RECEIVED']]]);

        $refund = $this->client($transport)->refundPayment('p1', '5.00', 'invoice 7', 'k2');

        self::assertSame('RECEIVED', $refund['status']);
        self::assertSame(
            ['paymentId' => 'p1', 'amount' => '5.00', 'reference' => 'invoice 7', 'idempotencyKey' => 'k2'],
            $transport->requests[0]['body']['variables']['input'],
        );
    }

    public function testAContactIsCreatedWithoutAnEmptyEmail(): void
    {
        $transport = FakeTransport::json(['data' => ['contactCreate' => ['id' => 'c1']]]);

        self::assertSame('c1', $this->client($transport)->createContact('org1', 'Jim Kirk', ''));
        self::assertSame(
            ['orgId' => 'org1', 'name' => 'Jim Kirk'],
            $transport->requests[0]['body']['variables']['input'],
        );
    }
}
