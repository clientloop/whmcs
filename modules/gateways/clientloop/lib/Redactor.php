<?php

declare(strict_types=1);

namespace ClientLoop\Whmcs;

final class Redactor
{
    private const SECRET_KEYS = ['apikey', 'api_key', 'authorization', 'secret', 'signingsecret', 'webhooksecret', 'previouswebhooksecret'];

    /**
     * Removes secrets from data bound for the WHMCS gateway log, which admins
     * can read and export.
     *
     * @param list<string> $secrets values to remove wherever they appear
     */
    public static function clean(mixed $data, array $secrets = []): mixed
    {
        $secrets = array_values(array_filter($secrets, static fn ($s) => is_string($s) && $s !== ''));
        return self::walk($data, $secrets);
    }

    /** @param list<string> $secrets */
    private static function walk(mixed $data, array $secrets): mixed
    {
        if (is_array($data)) {
            $clean = [];
            foreach ($data as $key => $value) {
                $isSecretKey = is_string($key) && in_array(strtolower($key), self::SECRET_KEYS, true);
                $clean[$key] = $isSecretKey ? '[removed]' : self::walk($value, $secrets);
            }
            return $clean;
        }
        if (is_string($data)) {
            $data = str_replace($secrets, '[removed]', $data);
            return preg_replace('/\b(ak|whsec)_[A-Za-z0-9_-]{8,}/', '[removed]', $data);
        }
        return $data;
    }
}
