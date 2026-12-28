<?php

declare(strict_types=1);

namespace Wedding\Tests;

use DomainException;
use OutOfBoundsException;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Wedding\AdminRegistryPurchases;
use Wedding\GiftOverviewReader;
use Wedding\Tests\support\LocalMariaDb;

/** @phpstan-import-type GiftRow from \Wedding\GiftOverview */
final class AdminRegistryPurchasesTest extends TestCase
{
    private static ?LocalMariaDb $database = null;
    private PDO $pdo;
    private AdminRegistryPurchases $purchases;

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
        $database = self::$database ?? throw new \LogicException('Database fixture not started');
        $database->reset();
        $this->pdo = $database->pdo;
        $this->pdo->exec("
            UPDATE registry_items SET
                received = 1, received_at = '2021-03-04',
                thank_you_written = 1, thank_you_written_at = '2021-04-05',
                thank_you_sent = 1, thank_you_sent_at = '2021-05-06',
                updated_at = '2021-02-03'
        ");
        $this->pdo->exec("UPDATE registry_items SET purchased_by = 'Stale', purchase_message = 'Old',
            purchased = NULL, updated_at = '2021-02-03' WHERE id = 2");
        $this->purchases = new AdminRegistryPurchases($this->pdo);
    }

    public function testMarkReplacesPurchaseDetailsAndLetsMariaDbUpdatePurchaseTime(): void
    {
        $before = $this->item(1);
        $message = str_repeat('é', 2000);
        $this->purchases->markPurchased(1, '  Morgan  ', "  $message!  ");

        $this->assertPurchaseChange($before, 1, 'Morgan', $message);
    }

    public function testMarkDistinguishesBlanksFromLiteralZeroAndAllowsMissingItems(): void
    {
        $this->purchases->markPurchased(999, 'Missing', '');
        $this->purchases->markPurchased(2, ' 0 ', ' 0 ');
        $item = $this->item(2);
        self::assertSame(1, $item['purchased']);
        self::assertSame('0', $item['purchased_by']);
        self::assertSame('0', $item['purchase_message']);

        $this->purchases->markPurchased(2, " \t", " \n");
        self::assertNull($this->item(2)['purchased_by']);
        self::assertNull($this->item(2)['purchase_message']);
    }

    public function testToggleClearsDetailsInBothDirectionsAndReportsMissingItems(): void
    {
        $first = $this->item(1);
        $second = $this->item(2);

        self::assertFalse($this->purchases->togglePurchased(999));
        self::assertTrue($this->purchases->togglePurchased(1));
        $this->assertPurchaseChange($first, 0);
        self::assertSame($second, $this->item(2));
        self::assertTrue($this->purchases->togglePurchased(2));
        $this->assertPurchaseChange($second, 1);
    }

    public function testBulkCountsPositiveSubmissionsAndClearsEvenStaleDetails(): void
    {
        $this->pdo->exec('UPDATE registry_items SET purchased = 0, updated_at = updated_at WHERE id = 2');
        $first = $this->item(1);
        $second = $this->item(2);
        self::assertSame(0, $this->purchases->bulkMarkAvailable([]));
        self::assertSame(0, $this->purchases->bulkMarkAvailable([-1, 0]));
        self::assertSame(3, $this->purchases->bulkMarkAvailable([2, 0, 999, 2, -1]));
        self::assertSame($first, $this->item(1));
        $this->assertPurchaseChange($second, 0);

        self::assertSame(2, $this->purchases->bulkMarkAvailable([1, 2]));
        $this->assertPurchaseChange($first, 0);
    }

    public function testUnmarkAndRemarkRestoreTheGiftWithItsPriorStatus(): void
    {
        $before = $this->item(1);
        $this->purchases->unmark(1);
        $this->assertPurchaseChange($before, 0);
        self::assertNull($this->registryGift());

        $this->purchases->markPurchased(1, 'Sam', 'Enjoy!');
        $gift = $this->registryGift();
        self::assertNotNull($gift);
        self::assertSame('Sam', $gift['from']);
        self::assertSame($before['admin_note'], $gift['admin_note']);
        self::assertTrue($gift['received']);
        self::assertTrue($gift['written']);
        self::assertTrue($gift['sent']);
    }

    public function testUnmarkSkipsAvailableItemsEvenWithStaleDetails(): void
    {
        $before = $this->item(2);
        $this->rejectUpdates();
        $this->purchases->unmark(2);
        self::assertSame($before, $this->item(2));
    }

    public function testUnmarkRejectsMissingItems(): void
    {
        $this->expectException(OutOfBoundsException::class);
        $this->purchases->unmark(999);
    }

    public function testUnmarkPropagatesFailedWritesAndLeavesThePurchaseIntact(): void
    {
        $before = $this->item(1);
        $this->rejectUpdates();
        try {
            $this->purchases->unmark(1);
            self::fail('Unmark reported success after a failed write');
        } catch (PDOException $error) {
            self::assertStringContainsString('purchase write failed', $error->getMessage());
        }
        self::assertSame($before, $this->item(1));
    }

    public function testEditCorrectsOnlyTheNameWithoutReorderingRecentPurchases(): void
    {
        $before = $this->item(1);
        $name = str_repeat('é', 255);
        self::assertSame($name, $this->purchases->editPurchaser(1, "  $name! "));
        self::assertSame(array_replace($before, ['purchased_by' => $name]), $this->item(1));
        self::assertSame('0', $this->purchases->editPurchaser(1, ' 0 '));
        self::assertSame('0', $this->item(1)['purchased_by']);
        self::assertSame('', $this->purchases->editPurchaser(1, " \t "));
        self::assertSame(array_replace($before, ['purchased_by' => null]), $this->item(1));
    }

    public function testEditRejectsMissingItems(): void
    {
        $this->expectException(OutOfBoundsException::class);
        $this->purchases->editPurchaser(999, 'Alex');
    }

    public function testEditRejectsAvailableItemsWithoutChangingDetails(): void
    {
        $before = $this->item(2);
        $this->expectException(DomainException::class);
        try {
            $this->purchases->editPurchaser(2, 'Alex');
        } finally {
            self::assertSame($before, $this->item(2));
        }
    }

    private function rejectUpdates(): void
    {
        $this->pdo->exec("CREATE TRIGGER refuse_purchase BEFORE UPDATE ON registry_items FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'purchase write failed'");
    }

    /**
     * @phpstan-impure
     * @return GiftRow|null
     */
    private function registryGift(): ?array
    {
        $result = GiftOverviewReader::fromLive(fn (): PDO => $this->pdo);
        self::assertNull($result['loadError']);
        foreach ($result['overview']->rows as $gift) {
            if ($gift['source'] === 'registry' && $gift['id'] === 1) {
                return $gift;
            }
        }
        return null;
    }

    /** @param array<string,mixed> $before */
    private function assertPurchaseChange(array $before, int $flag, ?string $name = null, ?string $message = null): void
    {
        self::assertIsInt($before['id']);
        $after = $this->item($before['id']);
        self::assertNotSame($before['updated_at'], $after['updated_at']);
        self::assertSame(array_replace($before, [
            'purchased' => $flag,
            'purchased_by' => $name,
            'purchase_message' => $message,
            'updated_at' => $after['updated_at'],
        ]), $after);
    }

    /** @return array<string,mixed> */
    private function item(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM registry_items WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        return $row;
    }
}
