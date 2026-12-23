<?php

declare(strict_types=1);

namespace Wedding\Tests\support;

use Throwable;

/** Runs a test fixture's public directory and router on an OS-assigned loopback port. */
final class LocalPhpServer
{
    private readonly OwnedProcess $process;
    public readonly string $origin;

    /** @param list<string> $phpOptions */
    public function __construct(string $root, array $phpOptions = [])
    {
        $this->process = new OwnedProcess([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1',
            ...$phpOptions, '-S', '127.0.0.1:0', '-t', $root . '/public', $root . '/router.php'], $root . '/server.log');
        try {
            $origin = '';
            $this->process->awaitReady(function () use (&$origin): bool {
                if (preg_match('~Development Server \((http://127\.0\.0\.1:\d+)\) started~', $this->log(), $match) !== 1) {
                    return false;
                }
                $origin = $match[1];
                return true;
            });
            $this->origin = $origin;
        } catch (Throwable $error) {
            $this->close();
            throw $error;
        }
    }

    public function log(): string
    {
        return $this->process->output();
    }

    public function close(): void
    {
        $this->process->stop();
    }
}
