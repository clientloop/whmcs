<?php

declare(strict_types=1);

namespace ClientLoop\Whmcs\Tests;

use ClientLoop\Whmcs\Transport;
use ClientLoop\Whmcs\TransportException;

final class FakeTransport implements Transport
{
    /** @var list<array{url: string, headers: array<string, string>, body: array<string, mixed>}> */
    public array $requests = [];

    /** @param array{status: int, body: string}|TransportException $response */
    public function __construct(private array|TransportException $response)
    {
    }

    public static function json(array $payload, int $status = 200): self
    {
        return new self(['status' => $status, 'body' => json_encode($payload, JSON_THROW_ON_ERROR)]);
    }

    public function post(string $url, array $headers, string $body): array
    {
        $this->requests[] = ['url' => $url, 'headers' => $headers, 'body' => json_decode($body, true)];
        if ($this->response instanceof TransportException) {
            throw $this->response;
        }
        return $this->response;
    }
}
