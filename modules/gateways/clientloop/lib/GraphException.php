<?php

declare(strict_types=1);

namespace ClientLoop\Whmcs;

use RuntimeException;

final class GraphException extends RuntimeException
{
    // Codes the graph answers with before it has asked the processor for
    // anything. Every other failure, CONFLICT included, can follow a request
    // that did move money.
    private const NOTHING_HAPPENED = [
        'VALIDATION_ERROR',
        'INVALID_FIELD',
        'FORBIDDEN',
        'UNAUTHENTICATED',
        'NOT_FOUND',
        'PREREQUISITE_NOT_MET',
    ];

    public function __construct(string $message, public readonly ?string $errorCode = null)
    {
        parent::__construct($message);
    }

    /** False when the request may have taken effect despite failing. */
    public function nothingHappened(): bool
    {
        return in_array($this->errorCode, self::NOTHING_HAPPENED, true);
    }
}
