<?php

declare(strict_types=1);

namespace Wedding;

final class RequestScheme
{
    /** @param array<mixed> $server */
    public static function fromServer(array $server): string
    {
        $https = $server['HTTPS'] ?? null;
        if (is_string($https) && $https !== '' && strtolower($https) !== 'off') {
            return 'https';
        }
        $scheme = $server['REQUEST_SCHEME'] ?? null;
        if (is_string($scheme) && strtolower($scheme) === 'https') {
            return 'https';
        }
        $port = $server['SERVER_PORT'] ?? null;
        if ((is_string($port) || is_int($port)) && (string) $port === '443') {
            return 'https';
        }
        return 'http';
    }
}
