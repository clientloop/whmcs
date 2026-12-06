<?php

declare(strict_types=1);

namespace ClientLoop\Whmcs\Runtime;

use ClientLoop\Whmcs\CurlTransport;
use ClientLoop\Whmcs\Environment;
use ClientLoop\Whmcs\GraphClient;
use ClientLoop\Whmcs\Redactor;
use RuntimeException;

/** The gateway as the merchant configured it. */
final class Module
{
    public const NAME = 'clientloop';

    /** @param list<string> $webhookSecrets */
    private function __construct(
        public readonly Environment $environment,
        public readonly string $orgId,
        public readonly GraphClient $graph,
        public readonly string $systemUrl,
        public readonly string $checkoutConfigurationId,
        public readonly array $webhookSecrets,
        private readonly string $apiKey,
    ) {
    }

    /**
     * @param array<string, mixed> $params gateway settings, as WHMCS passes them to a gateway function
     * @throws RuntimeException when the gateway is not fully configured
     */
    public static function fromParams(array $params): self
    {
        $orgId = trim((string) ($params['orgId'] ?? ''));
        $apiKey = trim((string) ($params['apiKey'] ?? ''));
        if ($orgId === '' || $apiKey === '') {
            throw new RuntimeException('ClientLoop Payments is not configured: the organization ID and API key are required.');
        }
        // Throws on an unknown value, so a bad setting cannot reach production.
        $environment = Environment::fromSetting((string) ($params['environment'] ?? ''));

        $secrets = [];
        foreach (['webhookSecret', 'previousWebhookSecret'] as $key) {
            $secret = trim((string) ($params[$key] ?? ''));
            if ($secret !== '') {
                $secrets[] = $secret;
            }
        }

        Schema::ensure();

        return new self(
            $environment,
            $orgId,
            new GraphClient($environment, $apiKey, new CurlTransport()),
            rtrim((string) ($params['systemurl'] ?? ''), '/') . '/',
            trim((string) ($params['checkoutConfigurationId'] ?? '')),
            $secrets,
            $apiKey,
        );
    }

    public function callbackUrl(): string
    {
        return $this->systemUrl . 'modules/gateways/callback/' . self::NAME . '.php';
    }

    public function log(string $status, mixed $data): void
    {
        logTransaction(self::NAME, $this->clean($data), (string) $this->clean($status));
    }

    /** Removes the configured secrets from anything bound for a log. */
    public function clean(mixed $data): mixed
    {
        return Redactor::clean($data, [$this->apiKey, ...$this->webhookSecrets]);
    }
}
