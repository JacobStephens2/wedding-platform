<?php

declare(strict_types=1);

namespace Wedding\Tests\support;

use Throwable;

/** Owns a loopback PHP server on a port assigned by the OS. */
final class LocalPhpServer
{
    private readonly OwnedProcess $process;
    public readonly string $origin;

    public function __construct(string $documentRoot, string $router, string $log)
    {
        $this->process = new OwnedProcess([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1',
            '-S', '127.0.0.1:0', '-t', $documentRoot, $router], $log);
        try {
            $port = '';
            $this->process->awaitReady(function () use (&$port): bool {
                if (preg_match('~Development Server \(http://127\.0\.0\.1:(\d+)\) started~', $this->log(), $match) !== 1) {
                    return false;
                }
                $port = $match[1];
                return true;
            });
            $this->origin = 'http://127.0.0.1:' . $port;
        } catch (Throwable $error) {
            $this->stop();
            throw $error;
        }
    }

    public function log(): string
    {
        return $this->process->output();
    }

    public function stop(): void
    {
        $this->process->stop();
    }
}
