<?php

declare(strict_types=1);

namespace Wedding\Tests\support;

use Throwable;

/** Serves the real guest list with a synthetic admin session and a disposable database. */
final class GuestListHttp
{
    private readonly TemporaryDirectory $directory;
    private ?OwnedProcess $server = null;
    public readonly string $origin;
    public const SESSION_COOKIE = 'PHPSESSID=guest-list-test';
    public const CSRF_TOKEN = 'guest-list-fixture-token';

    public function __construct(LocalMariaDb $database)
    {
        $this->directory = new TemporaryDirectory('guest-list-http');
        $root = $this->directory->path;
        $repo = dirname(__DIR__, 2);
        try {
            foreach (['public/includes', 'private', 'sessions'] as $path) {
                mkdir($root . '/' . $path, 0700, true);
            }
            foreach (['public/admin-guests.php', 'public/includes/admin_menu.php', 'public/includes/theme_init.php',
                'private/admin_auth.php', 'private/admin_sample.php'] as $path) {
                copy($repo . '/' . $path, $root . '/' . $path);
            }
            foreach (['public/css', 'public/favicon.ico'] as $path) {
                symlink($repo . '/' . $path, $root . '/' . $path);
            }
            file_put_contents($root . '/sessions/sess_guest-list-test',
                'admin_authenticated|b:1;csrf_token|' . serialize(self::CSRF_TOKEN));
            file_put_contents($root . '/private/config.php', '<?php require '
                . var_export($repo . '/vendor/autoload.php', true) . ';'
                . 'ini_set("session.save_path", ' . var_export($root . '/sessions', true) . ');'
                . 'function content(string $key, ?string $default = null): ?string { return $default; }');
            file_put_contents($root . '/private/db.php', '<?php function getDbConnection(): PDO {'
                . 'return new PDO(' . var_export($database->dsn, true) . ', '
                . var_export($database->username, true) . ', "", [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, '
                . 'PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]); }');
            file_put_contents($root . '/router.php', <<<'PHP'
                <?php
                if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/admin-guests') {
                    require __DIR__ . '/public/admin-guests.php';
                    return true;
                }
                return false;
                PHP);
            $this->server = new OwnedProcess([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1',
                '-S', '127.0.0.1:0', '-t', $root . '/public', $root . '/router.php'], $root . '/server.log');
            $port = '';
            $this->server->awaitReady(function () use (&$port): bool {
                if (preg_match('/Development Server \\(http:\\/\\/127\\.0\\.0\\.1:(\\d+)\\) started/', $this->server?->output() ?? '', $match) !== 1) {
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

    public static function createSchema(LocalMariaDb $database): void
    {
        $sql = dirname(__DIR__, 2) . '/private/sql/';
        foreach (['create_guests_table', 'create_mailing_addresses_table', 'add_phone_column', 'add_plus_one_columns',
            'add_ceremony_reception_columns', 'add_rehearsal_invited_column', 'add_plus_one_rehearsal_invited_column',
            'add_is_child_columns', 'add_is_infant_columns', 'add_age_columns', 'add_notes_column'] as $migration) {
            $database->pdo->exec((string) file_get_contents($sql . $migration . '.sql'));
        }
    }

    public static function seed(LocalMariaDb $database): void
    {
        $database->pdo->exec(<<<'SQL'
            TRUNCATE TABLE mailing_addresses;
            TRUNCATE TABLE guests;
            INSERT INTO guests (first_name, last_name, group_name, mailing_group, rehearsal_invited, is_child) VALUES
                ('Alex', 'Arbor', 'Arbor Family', 10, 0, 0),
                ('Blair', 'Birch', 'Birch Family', 20, 1, 1);
            INSERT INTO mailing_addresses (mailing_group, city) VALUES (10, 'Oakville');
            SQL);
    }

    public function close(): void
    {
        $this->server?->stop();
        $this->server = null;
        $this->directory->remove();
    }
}
