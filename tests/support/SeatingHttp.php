<?php

declare(strict_types=1);

namespace Wedding\Tests\support;

use Throwable;

/** Runs the real seating pages in sample mode over loopback HTTP. Sample mode needs no database. */
final class SeatingHttp
{
    private readonly TemporaryDirectory $directory;
    private ?OwnedProcess $server = null;
    public readonly string $origin;

    public function __construct()
    {
        $this->directory = new TemporaryDirectory('seating-http');
        $root = $this->directory->path;
        $repo = dirname(__DIR__, 2);
        try {
            foreach (['public/includes', 'private', 'sessions'] as $path) {
                mkdir($root . '/' . $path, 0700, true);
            }
            foreach (['public/admin-seating.php', 'public/admin-rehearsal-seating.php',
                'public/includes/admin_menu.php', 'public/includes/theme_init.php',
                'private/admin_auth.php', 'private/admin_sample.php'] as $path) {
                copy($repo . '/' . $path, $root . '/' . $path);
            }
            foreach (['vendor', 'public/css', 'public/favicon.ico'] as $path) {
                symlink($repo . '/' . $path, $root . '/' . $path);
            }
            file_put_contents($root . '/private/config.php', <<<'PHP'
                <?php
                require __DIR__ . '/../vendor/autoload.php';
                const BASE_URL = 'https://wedding.example';
                ini_set('session.save_path', __DIR__ . '/../sessions');
                function content(string $key, ?string $default = null): ?string {
                    return $key === 'couple_names' ? 'Sample Couple' : $default;
                }
                PHP);
            file_put_contents($root . '/private/db.php', <<<'PHP'
                <?php
                function getDbConnection(): PDO {
                    throw new Exception('seating sample-mode harness has no database');
                }
                PHP);
            file_put_contents($root . '/router.php', <<<'PHP'
                <?php
                $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
                if ($path === '/admin-seating' || $path === '/admin-rehearsal-seating') {
                    require __DIR__ . '/public' . $path . '.php';
                    return true;
                }
                return false;
                PHP);
            $this->server = new OwnedProcess([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1',
                '-S', '127.0.0.1:0', '-t', $root . '/public', $root . '/router.php'], $root . '/server.log');
            $port = '';
            $this->server->awaitReady(function () use (&$port): bool {
                if (preg_match('/Development Server \(http:\/\/127\.0\.0\.1:(\d+)\) started/', $this->log(), $match) !== 1) {
                    return false;
                }
                $port = $match[1];
                return true;
            });
            $this->origin = 'http://127.0.0.1:' . $port;
        } catch (Throwable $error) {
            $this->close();
            throw $error;
        }
    }

    public function log(): string
    {
        return $this->server?->output() ?? '';
    }

    public function close(): void
    {
        $this->server?->stop();
        $this->server = null;
        $this->directory->remove();
    }
}
