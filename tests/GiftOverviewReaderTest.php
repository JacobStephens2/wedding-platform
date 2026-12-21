<?php

declare(strict_types=1);

namespace Wedding\Tests;

use Exception;
use LogicException;
use PDO;
use PHPUnit\Framework\TestCase;
use Wedding\GiftOverviewReader;
use Wedding\Tests\support\LocalMariaDb;

final class GiftOverviewReaderTest extends TestCase
{
    private static ?LocalMariaDb $database = null;

    public static function setUpBeforeClass(): void
    {
        self::$database = new LocalMariaDb();
    }

    public static function tearDownAfterClass(): void
    {
        self::$database?->close();
        self::$database = null;
    }

    protected function setUp(): void
    {
        self::database()->reset();
    }

    public function testLiveOverviewKeepsPurchasedGiftsSummariesAndSourceOrderOnTies(): void
    {
        $pdo = self::database()->pdo;
        $pdo->exec("
            INSERT INTO registry_items (id, title, price, purchased, purchased_by)
            VALUES (3, 'a KETTLE', 12.50, 1, ' Registry guest');
            INSERT INTO gifts (id, description, purchaser_name, value, created_at)
            VALUES (3, 'A kettle', 'Registry guest', 10, '2022-01-01'),
                   (4, 'a KETTLE', 'Registry guest', 20, '2023-01-01');
            INSERT INTO house_fund_contributions (id, amount, contributor_name, created_at)
            VALUES (2, 25, 'House guest', '2021-01-01');
            INSERT INTO honeymoon_fund_contributions (id, amount, contributor_name, created_at)
            VALUES (2, 75, 'Honeymoon guest', '2021-01-01');
        ");

        ['overview' => $overview, 'loadError' => $loadError] = GiftOverviewReader::fromLive(static fn (): PDO => $pdo);

        self::assertNull($loadError);
        self::assertSame([
            ['cash', 2, 'Cash', 'Cash guest', 100.0],
            ['honeymoonfund', 2, 'Honeymoon Fund contribution', 'Honeymoon guest', 75.0],
            ['honeymoonfund', 1, 'Honeymoon Fund contribution', 'Honeymoon guest', 150.0],
            ['housefund', 2, 'House Fund contribution', 'House guest', 25.0],
            ['housefund', 1, 'House Fund contribution', 'House guest', 125.0],
            ['offregistry', 1, 'A vase', 'Manual guest', 50.0],
            ['registry', 3, 'a KETTLE', 'Registry guest', 12.50],
            ['registry', 1, 'A kettle', 'Registry guest', 42.50],
            ['offregistry', 4, 'a KETTLE', 'Registry guest', 20.0],
            ['offregistry', 3, 'A kettle', 'Registry guest', 10.0],
        ], array_map(static fn (array $row): array => [
            $row['source'], $row['id'], $row['title'], $row['from'], $row['price'],
        ], $overview->rows));
        self::assertSame([
            'total_gifts' => 10, 'awaiting_delivery' => 2, 'completed' => 0,
            'written' => 0, 'sent' => 0, 'outstanding' => 10,
            'registry_value' => 55.0, 'offregistry_value' => 80.0, 'cash_value' => 100.0,
            'housefund_value' => 150.0, 'honeymoonfund_value' => 225.0, 'total_value' => 610.0,
        ], $overview->summary);
    }

    public function testLiveOverviewKeepsSuccessfulSourcesWhenTheHouseFundReadFails(): void
    {
        $pdo = self::database()->pdo;
        $pdo->exec('RENAME TABLE house_fund_contributions TO hidden_house_fund_contributions');
        try {
            ['overview' => $overview, 'loadError' => $loadError] = GiftOverviewReader::fromLive(static fn (): PDO => $pdo);

            self::assertNotNull($loadError);
            self::assertStringContainsString('house_fund_contributions', $loadError);
            self::assertSame(['cash', 'offregistry', 'registry'], array_column($overview->rows, 'source'));
            self::assertSame(3, $overview->summary['total_gifts']);
            self::assertSame(192.50, $overview->summary['total_value']);
            self::assertSame(0.0, $overview->summary['housefund_value']);
            self::assertSame(0.0, $overview->summary['honeymoonfund_value']);
        } finally {
            $pdo->exec('RENAME TABLE hidden_house_fund_contributions TO house_fund_contributions');
        }
    }

    public function testEmptyLiveOverviewHasNoLoadError(): void
    {
        $pdo = self::database()->pdo;
        $pdo->exec('DELETE FROM registry_items; DELETE FROM gifts; DELETE FROM house_fund_contributions; DELETE FROM honeymoon_fund_contributions');

        ['overview' => $overview, 'loadError' => $loadError] = GiftOverviewReader::fromLive(static fn (): PDO => $pdo);

        self::assertNull($loadError);
        self::assertSame([], $overview->rows);
        self::assertSame(0, $overview->summary['total_gifts']);
        self::assertSame(0.0, $overview->summary['total_value']);
    }

    public function testConnectionFailureReturnsAnEmptyOverviewAndTheRawError(): void
    {
        ['overview' => $overview, 'loadError' => $loadError] = GiftOverviewReader::fromLive(
            static fn (): never => throw new Exception('Connection failed <details> & retry'),
        );

        self::assertSame('Connection failed <details> & retry', $loadError);
        self::assertSame([], $overview->rows);
        self::assertSame(0, $overview->summary['total_gifts']);
        self::assertSame(0.0, $overview->summary['total_value']);
    }

    private static function database(): LocalMariaDb
    {
        return self::$database ?? throw new LogicException('Database fixture not started');
    }
}
