<?php

declare(strict_types=1);

namespace ClientLoop\Whmcs;

use InvalidArgumentException;

final class Environment
{
    public const CHECKOUT_SCRIPT_URL = 'https://js.clientloop.com/checkout.iife.js';

    private const GRAPH_URLS = [
        'prod' => 'https://graph.clientloop.com/',
        'stage' => 'https://graph.stage.clientloop.com/',
    ];

    private function __construct(public readonly string $name)
    {
    }

    public static function fromSetting(string $setting): self
    {
        // An unrecognised setting must not fall back to production: that would
        // send a test key to the live graph, or take a real payment.
        if (!isset(self::GRAPH_URLS[$setting])) {
            throw new InvalidArgumentException('Unknown ClientLoop environment "' . $setting . '".');
        }
        return new self($setting);
    }

    public function graphUrl(): string
    {
        return self::GRAPH_URLS[$this->name];
    }
}
