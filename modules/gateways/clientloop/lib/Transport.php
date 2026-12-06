<?php

declare(strict_types=1);

namespace ClientLoop\Whmcs;

interface Transport
{
    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     * @throws TransportException when no response was received
     */
    public function post(string $url, array $headers, string $body): array;
}
