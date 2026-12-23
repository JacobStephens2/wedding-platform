<?php

declare(strict_types=1);

namespace Wedding\Tests\support;

use Throwable;

/** The real Content and Gallery pages with a test-owned database, session and photos directory. */
final class ContentGalleryHttp
{
    private readonly TemporaryDirectory $directory;
    private ?OwnedProcess $server = null;
    private readonly string $origin;

    public function __construct(LocalMariaDb $database)
    {
        LocalHttpRequest::requireCurl();
        $this->directory = new TemporaryDirectory('content-gallery-http');
        $root = $this->directory->path;
        $repo = dirname(__DIR__, 2);

        try {
            foreach (['public/includes', 'private/photos/gallery', 'sessions'] as $path) {
                mkdir($root . '/' . $path, 0700, true);
            }
            foreach (['public/admin-content.php', 'public/admin-gallery.php', 'public/includes/admin_menu.php',
                'public/includes/theme_init.php', 'private/admin_auth.php', 'private/admin_sample.php',
                'private/content.php', 'private/content_defaults.php'] as $path) {
                copy($repo . '/' . $path, $root . '/' . $path);
            }
            symlink($repo . '/vendor', $root . '/vendor');
            file_put_contents($root . '/sessions/sess_content-gallery', 'admin_authenticated|b:1;');
            file_put_contents($root . '/private/config.php', <<<'PHP'
                <?php
                require __DIR__ . '/../vendor/autoload.php';
                require __DIR__ . '/content.php';
                ini_set('session.save_path', __DIR__ . '/../sessions');
                PHP);
            file_put_contents($root . '/private/db.php', '<?php function getDbConnection(): PDO {'
                . 'return new PDO(' . var_export($database->dsn, true) . ', '
                . var_export($database->username, true) . ', "", [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, '
                . 'PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]); }');
            file_put_contents($root . '/router.php', <<<'PHP'
                <?php
                $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
                if (in_array($path, ['/admin-content', '/admin-gallery'], true)) {
                    require __DIR__ . '/public' . $path . '.php';
                    return true;
                }
                return false;
                PHP);
            $server = $this->server = new OwnedProcess([PHP_BINARY, '-d', 'display_errors=0',
                '-d', 'upload_tmp_dir=' . $root, '-S', '127.0.0.1:0', '-t', $root . '/public',
                $root . '/router.php'], $root . '/server.log');
            $port = '';
            $server->awaitReady(static function () use ($server, &$port): bool {
                if (preg_match('~Development Server \(http://127\.0\.0\.1:(\d+)\) started~', $server->output(), $match) !== 1) {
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

    /** @return array{status:int,body:string,headers:string} */
    public function get(string $path): array
    {
        return LocalHttpRequest::send($this->origin . $path, 'GET', '', ['Cookie: PHPSESSID=content-gallery']);
    }

    /** @return array{status:int,body:string,headers:string} */
    public function post(string $path, string $body, string $contentType = 'application/x-www-form-urlencoded', bool $sameOrigin = true): array
    {
        $headers = [
            'Cookie: PHPSESSID=content-gallery',
            'Content-Type: ' . $contentType,
        ];
        if ($sameOrigin) {
            $headers[] = 'Origin: ' . $this->origin;
        }
        return LocalHttpRequest::send($this->origin . $path, 'POST', $body, $headers);
    }

    /** @return list<string> */
    public function uploadedPhotos(): array
    {
        return array_values(array_diff(scandir($this->directory->path . '/private/photos/gallery') ?: [], ['.', '..']));
    }

    public function close(): void
    {
        $this->server?->stop();
        $this->server = null;
        $this->directory->remove();
    }
}
