<?php

declare(strict_types=1);

namespace Callisto\Sdk\Support;

/**
 * The transport rule for every endpoint that carries a secret or captured data
 * (the Logs endpoint, the error DSN): https only. Plain http is accepted for a
 * local development host only: `localhost`, `127.0.0.1`, `::1` and any
 * `*.localhost` name.
 *
 * @internal
 */
final class SecureUrl
{
    private const LOCAL_HOSTS = ['localhost', '127.0.0.1', '::1'];

    public static function isAllowed(string $url): bool
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            return false;
        }

        return match (strtolower($parts['scheme'])) {
            'https' => true,
            'http' => self::isLocalHost($parts['host']),
            default => false,
        };
    }

    public static function isLocalHost(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));

        return in_array($host, self::LOCAL_HOSTS, true) || str_ends_with($host, '.localhost');
    }
}
