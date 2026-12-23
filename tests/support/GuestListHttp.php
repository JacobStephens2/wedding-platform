<?php

declare(strict_types=1);

namespace Wedding\Tests\support;

use Throwable;

/** Serves the Guest List and seating pages with synthetic sessions and a disposable database. */
final class GuestListHttp
{
    private readonly TemporaryDirectory $directory;
    private ?LocalPhpServer $server = null;
    public readonly string $origin;
    public const SESSION_COOKIE = 'PHPSESSID=guest-list-test';
    public const REHEARSAL_SESSION_COOKIE = 'PHPSESSID=rehearsal-seating-test';
    public const CSRF_TOKEN = 'guest-list-fixture-token';

    public function __construct(LocalMariaDb $database)
    {
        $this->directory = new TemporaryDirectory('guest-list-http');
        $root = $this->directory->path;
        $repo = dirname(__DIR__, 2);
        try {
            foreach (['public/includes', 'public/api', 'private', 'sessions'] as $path) {
                mkdir($root . '/' . $path, 0700, true);
            }
            $routes = ['/admin-guests', '/admin-seating', '/admin-rehearsal-seating', '/api/seating',
                '/api/rehearsal-seating', '/api/admin-submit-rsvp', '/api/guest-group'];
            foreach ($routes as $route) {
                copy($repo . '/public' . $route . '.php', $root . '/public' . $route . '.php');
            }
            foreach (['public/includes/admin_menu.php', 'public/includes/theme_init.php',
                'private/admin_auth.php', 'private/admin_sample.php'] as $path) {
                copy($repo . '/' . $path, $root . '/' . $path);
            }
            foreach (['public/css', 'public/favicon.ico', 'public/js'] as $path) {
                symlink($repo . '/' . $path, $root . '/' . $path);
            }
            file_put_contents($root . '/sessions/sess_guest-list-test',
                'admin_authenticated|b:1;csrf_token|' . serialize(self::CSRF_TOKEN));
            file_put_contents($root . '/sessions/sess_rehearsal-seating-test',
                'rehearsal_seating_authenticated|b:1;csrf_token|' . serialize(self::CSRF_TOKEN));
            file_put_contents($root . '/private/config.php', '<?php require '
                . var_export($repo . '/vendor/autoload.php', true) . ';'
                . 'define("BASE_URL", "http://example.invalid");'
                . 'ini_set("session.save_path", ' . var_export($root . '/sessions', true) . ');'
                . 'function content(string $key, ?string $default = null): ?string { return $default; }');
            file_put_contents($root . '/private/db.php', '<?php function getDbConnection(): PDO {'
                . 'return new PDO(' . var_export($database->dsn, true) . ', '
                . var_export($database->username, true) . ', "", [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, '
                . 'PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]); }');
            file_put_contents($root . '/router.php', '<?php '
                . '$path = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
                . 'if (in_array($path, ' . var_export($routes, true) . ', true)) {'
                . 'require __DIR__ . "/public" . $path . ".php"; return true; } return false;');
            $this->server = new LocalPhpServer($root . '/public', $root . '/router.php', $root . '/server.log');
            $this->origin = $this->server->origin;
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

    public static function createSeatingSchema(LocalMariaDb $database): void
    {
        self::createSchema($database);
        $sql = dirname(__DIR__, 2) . '/private/sql/';
        foreach (['create_seating_tables', 'create_rehearsal_seating_tables', 'add_plus_one_seat_before',
            'add_plus_one_seat_number'] as $migration) {
            $database->pdo->exec((string) file_get_contents($sql . $migration . '.sql'));
        }
    }

    public static function seedSeating(LocalMariaDb $database): void
    {
        self::seed($database);
        $database->pdo->exec(<<<'SQL'
            DELETE FROM seating_tables;
            DELETE FROM rehearsal_seating_tables;
            INSERT INTO seating_tables (id, table_number, table_name, pos_x, pos_y) VALUES
                (1, 1, 'Oak', 20, 30), (2, 2, 'Birch', 50, 60);
            INSERT INTO rehearsal_seating_tables (id, table_number, table_name, pos_x, pos_y) VALUES
                (1, 1, 'Cedar', 20, 30), (2, 2, 'Maple', 50, 60);
            UPDATE guests SET has_plus_one = 1, seating_table_id = 1, rehearsal_table_id = 1,
                seat_number = 1, rehearsal_seat_number = 1, rehearsal_invited = 1, reception_attending = 'yes'
                WHERE id = 1;
            SQL);
    }

    public function close(): void
    {
        $this->server?->stop();
        $this->server = null;
        $this->directory->remove();
    }
}
