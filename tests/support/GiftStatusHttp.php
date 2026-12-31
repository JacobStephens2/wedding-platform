<?php

declare(strict_types=1);

namespace Wedding\Tests\support;

use Throwable;

/** Real HTTP requests to unchanged callers with test-owned configuration only. */
final class GiftStatusHttp
{
    private readonly TemporaryDirectory $directory;
    private ?LocalPhpServer $server = null;
    private readonly string $origin;

    public function __construct(LocalMariaDb $database)
    {
        LocalHttpRequest::requireCurl();
        $this->directory = new TemporaryDirectory('gift-http');
        $root = $this->directory->path;
        $repo = dirname(__DIR__, 2);
        try {
            foreach (['public/api', 'public/includes', 'private', 'sessions'] as $path) {
                mkdir($root . '/' . $path, 0700, true);
            }
            $routes = ['/admin-gifts', '/admin-registry', '/admin-house-fund', '/admin-honeymoon-fund',
                '/check-rsvps',
                '/api/toggle-gift-status', '/api/delete-registry-item', '/api/unmark-registry-purchase',
                '/api/update-purchaser', '/api/update-gift-value'];
            $entrypoints = array_map(static fn (string $route): string => 'public' . $route . '.php', $routes);
            foreach ([...$entrypoints, 'private/admin_fund_manager.php',
                'public/includes/admin_menu.php', 'public/includes/theme_init.php',
                'private/admin_auth.php', 'private/admin_sample.php'] as $path) {
                copy($repo . '/' . $path, $root . '/' . $path);
            }
            foreach (['public/css', 'public/favicon.ico'] as $path) {
                symlink($repo . '/' . $path, $root . '/' . $path);
            }
            file_put_contents($root . '/sessions/sess_synthetic', 'registry_admin_authenticated|b:1;');
            file_put_contents($root . '/private/config.php', '<?php require '
                . var_export($repo . '/vendor/autoload.php', true) . ';'
                . '$defaults = require ' . var_export($repo . '/private/content_defaults.php', true) . ';'
                . 'date_default_timezone_set("Pacific/Honolulu");'
                . '$_ENV["REGISTRY_ADMIN_PASSWORD"] = "registry-fixture";'
                . '$_ENV["RSVP_CHECK_PASSWORD"] = "rsvp-fixture";'
                . 'if (isset($_SERVER["HTTP_X_TEST_HTTPS"])) { $_SERVER["HTTPS"] = "on"; }'
                . 'if (isset($_SERVER["HTTP_X_TEST_TLS_PROXY"])) { define("BASE_URL", "https://127.0.0.1"); }'
                . 'ini_set("session.save_path", ' . var_export($root . '/sessions', true) . ');'
                . 'if (($_SERVER["HTTP_X_TEST_AUTHORIZED"] ?? "") === "1") { session_id("synthetic"); }'
                . 'function content(string $key, ?string $default = null): ?string {'
                . 'global $defaults; return $defaults["scalars"][$key] ?? $default; }');
            file_put_contents($root . '/private/db.php', '<?php function getDbConnection(): PDO {'
                . 'file_put_contents(' . var_export($root . '/acquisitions', true) . ', "connection\n", FILE_APPEND);'
                . 'if (($_SERVER["HTTP_X_TEST_FAIL_DB"] ?? "") === "1") { throw new PDOException("owned connection failure"); }'
                . '$pdo = new PDO(' . var_export($database->dsn, true) . ', '
                . var_export($database->username, true) . ', "", [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,'
                . 'PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);'
                . '$pdo->exec("SET time_zone = \'+00:00\'"); return $pdo; }');
            file_put_contents($root . '/router.php', '<?php '
                . '$path = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
                . 'if (in_array($path, ' . var_export($routes, true) . ', true)) {'
                . 'require __DIR__ . "/public" . $path . ".php"; return true; }'
                . 'return false;');
            $this->server = new LocalPhpServer($root);
            $this->origin = $this->server->origin;
        } catch (Throwable $error) {
            $this->close();
            throw $error;
        }
    }

    /**
     * @param list<string> $headers
     * @param non-empty-string $method
     * @return array{status:int,body:string,headers:string}
     */
    public function request(string $path, string $method = 'GET', string $body = '', array $headers = []): array
    {
        return LocalHttpRequest::send($this->origin() . $path, $method, $body, $headers);
    }

    public function origin(): string
    {
        return $this->origin;
    }

    public function acquiredDatabase(): bool
    {
        return is_file($this->directory->path . '/acquisitions');
    }

    public function clearAcquisitions(): void
    {
        $path = $this->directory->path . '/acquisitions';
        if (is_file($path)) {
            unlink($path);
        }
    }

    public function log(): string
    {
        return $this->server?->log() ?? '';
    }

    public function close(): void
    {
        $this->server?->close();
        $this->server = null;
        $this->directory->remove();
    }
}
