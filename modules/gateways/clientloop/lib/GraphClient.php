<?php

declare(strict_types=1);

namespace ClientLoop\Whmcs;

final class GraphClient
{
    private const SESSION_FIELDS = 'id orgId status amount currency contactId transactionRef paymentId'
        . ' storePaymentMethod storePaymentMethodResult paymentMethodId metadata { key value }';

    private const PAYMENT_FIELDS = 'id orgId status amount currency instrument paymentSessionId paymentMethodId';

    private const METHOD_FIELDS = 'id orgId contactId type status deletedAt'
        . ' card { brand last4 expirationMonth expirationYear }'
        . ' bankAccount { institutionName last4 accountType }';

    public function __construct(
        private readonly Environment $environment,
        private readonly string $apiKey,
        private readonly Transport $transport,
    ) {
    }

    /**
     * @param array<string, mixed> $variables
     * @return array<string, mixed> the GraphQL `data` object
     * @throws GraphException
     */
    public function request(string $query, array $variables = []): array
    {
        try {
            $response = $this->transport->post(
                $this->environment->graphUrl(),
                ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $this->apiKey],
                json_encode(['query' => $query, 'variables' => (object) $variables], JSON_THROW_ON_ERROR),
            );
        } catch (TransportException $e) {
            throw new GraphException('ClientLoop could not be reached: ' . $e->getMessage());
        }

        $decoded = json_decode($response['body'], true);
        if (!is_array($decoded)) {
            throw new GraphException('Unexpected response from ClientLoop (HTTP ' . $response['status'] . ')');
        }
        if (!empty($decoded['errors'])) {
            $error = $decoded['errors'][0];
            throw new GraphException(
                is_string($error['message'] ?? null) ? $error['message'] : 'ClientLoop request failed',
                is_string($error['extensions']['code'] ?? null) ? $error['extensions']['code'] : null,
            );
        }
        if (!isset($decoded['data']) || !is_array($decoded['data'])) {
            throw new GraphException('ClientLoop returned no data (HTTP ' . $response['status'] . ')');
        }
        return $decoded['data'];
    }

    /** @return string the new contact's id */
    public function createContact(string $orgId, string $name, ?string $email): string
    {
        $input = ['orgId' => $orgId, 'name' => $name];
        if ($email !== null && $email !== '') {
            $input['email'] = $email;
        }
        $data = $this->request(
            'mutation($input: ContactCreateInput!) { contactCreate(input: $input) { id } }',
            ['input' => $input],
        );
        return (string) $data['contactCreate']['id'];
    }

    /**
     * @param array<string, mixed> $input a CreatePaymentSessionInput
     * @return array<string, mixed>
     */
    public function createPaymentSession(array $input): array
    {
        $data = $this->request(
            'mutation($input: CreatePaymentSessionInput!) { createPaymentSession(input: $input) { '
                . self::SESSION_FIELDS . ' } }',
            ['input' => $input],
        );
        return $data['createPaymentSession'];
    }

    /** @return array<string, mixed>|null */
    public function paymentSession(string $id): ?array
    {
        $data = $this->request(
            'query($id: ID!) { paymentSession(id: $id) { ' . self::SESSION_FIELDS . ' } }',
            ['id' => $id],
        );
        return $data['paymentSession'] ?? null;
    }

    /** @return array<string, mixed>|null */
    public function payment(string $id): ?array
    {
        $data = $this->request(
            'query($id: ID!) { payment(id: $id) { ' . self::PAYMENT_FIELDS . ' } }',
            ['id' => $id],
        );
        return $data['payment'] ?? null;
    }

    /** @return array<string, mixed>|null */
    public function paymentMethod(string $id): ?array
    {
        $data = $this->request(
            'query($id: ID!) { paymentMethod(id: $id) { ' . self::METHOD_FIELDS . ' } }',
            ['id' => $id],
        );
        return $data['paymentMethod'] ?? null;
    }

    /**
     * @param array<string, mixed> $input a PaymentMethodChargeInput
     * @return array{success: bool, message: ?string, payment: ?array<string, mixed>}
     */
    public function chargePaymentMethod(array $input): array
    {
        $data = $this->request(
            'mutation($input: PaymentMethodChargeInput!) { paymentMethodCharge(input: $input) { success message payment { '
                . self::PAYMENT_FIELDS . ' } } }',
            ['input' => $input],
        );
        $result = $data['paymentMethodCharge'];
        return [
            'success' => ($result['success'] ?? false) === true,
            'message' => isset($result['message']) ? (string) $result['message'] : null,
            'payment' => is_array($result['payment'] ?? null) ? $result['payment'] : null,
        ];
    }

    /** @return array<string, mixed> */
    public function refundPayment(string $paymentId, string $amount, string $reference, string $idempotencyKey): array
    {
        $data = $this->request(
            'mutation($input: PaymentRefundInput!) { paymentRefund(input: $input) { id paymentId amount currency status } }',
            ['input' => [
                'paymentId' => $paymentId,
                'amount' => $amount,
                'reference' => $reference,
                'idempotencyKey' => $idempotencyKey,
            ]],
        );
        return $data['paymentRefund'];
    }

    public function deletePaymentMethod(string $orgId, string $id): void
    {
        $this->request(
            'mutation($input: DeletePaymentMethodInput!) { deletePaymentMethod(input: $input) { id deletedAt } }',
            ['input' => ['orgId' => $orgId, 'id' => $id]],
        );
    }
}
