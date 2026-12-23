--TEST--
The guest list fixture closes the database when schema setup fails
--FILE--
<?php

namespace Wedding\Tests\support {
    final class LocalHttpRequest
    {
        public static function requireCurl(): void {}
    }

    final class LocalMariaDb
    {
        public static bool $closed = false;

        public function close(): void
        {
            self::$closed = true;
        }
    }

    final class GuestListHttp
    {
        public static function createSchema(LocalMariaDb $database): void
        {
            throw new \RuntimeException('fixture schema failure');
        }
    }
}

namespace {
    require dirname(__DIR__) . '/vendor/autoload.php';
    try {
        \Wedding\Tests\GuestListEntrypointTest::setUpBeforeClass();
    } catch (\RuntimeException $error) {
        if ($error->getMessage() !== 'fixture schema failure') {
            throw $error;
        }
        if (!\Wedding\Tests\support\LocalMariaDb::$closed) {
            echo "Database fixture was not closed after schema failure.\n";
            exit(1);
        }
        echo "Database fixture closed after schema failure.\n";
        exit(0);
    }
    throw new \RuntimeException('Expected schema failure to propagate');
}
?>
--EXPECT--
Database fixture closed after schema failure.
