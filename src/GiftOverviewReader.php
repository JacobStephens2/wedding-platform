<?php

declare(strict_types=1);

namespace Wedding;

use Exception;
use PDO;
use RuntimeException;

/**
 * Reads Gift overview snapshots for the Gift Manager.
 *
 * @phpstan-import-type RegistryPurchase from GiftOverview
 * @phpstan-import-type ManualGift from GiftOverview
 * @phpstan-import-type FundContribution from GiftOverview
 * @phpstan-type ReadResult array{overview:GiftOverview, loadError:?string}
 */
final class GiftOverviewReader
{
    /**
     * Read the committed fixtures after the admin bootstrap loads private/admin_sample.php.
     *
     * @return ReadResult
     */
    public static function fromSample(): array
    {
        return [
            'overview' => GiftOverview::fromSources(
                registryPurchases: array_values(array_filter(
                    getSampleRegistryItems(),
                    static fn (array $item): bool => !empty($item['purchased']),
                )),
                manualGifts: getSampleGifts(),
                houseFundContributions: getSampleHouseFundContributions(),
                honeymoonFundContributions: getSampleHoneymoonFundContributions(),
            ),
            'loadError' => null,
        ];
    }

    /**
     * Return the snapshot from the sources read before the first failure, with its raw message.
     *
     * @param callable():PDO $connect provides a lazy connection in PDO exception mode
     * @return ReadResult
     */
    public static function fromLive(callable $connect): array
    {
        $registryPurchases = [];
        $manualGifts = [];
        $houseFundContributions = [];
        $honeymoonFundContributions = [];
        $loadError = null;
        try {
            $pdo = $connect();
            /** @var list<RegistryPurchase> $registryPurchases */
            $registryPurchases = self::fetchRows($pdo, "
                SELECT id, title, price, purchased_by, purchase_message, admin_note,
                       received, received_at,
                       thank_you_written, thank_you_written_at,
                       thank_you_sent, thank_you_sent_at, updated_at
                FROM registry_items
                WHERE purchased = 1
                ORDER BY (purchased_by IS NULL OR purchased_by = '') ASC,
                         LOWER(purchased_by) ASC,
                         LOWER(title) ASC,
                         id ASC
            ");

            /** @var list<ManualGift> $manualGifts */
            $manualGifts = self::fetchRows($pdo, "
                SELECT id, description, purchaser_name, notes, received_on, value, is_cash,
                       thank_you_written, thank_you_written_at,
                       thank_you_sent, thank_you_sent_at, created_at
                FROM gifts
                ORDER BY (thank_you_written AND thank_you_sent) ASC,
                         (purchaser_name IS NULL OR purchaser_name = '') ASC,
                         LOWER(purchaser_name) ASC,
                         created_at DESC
            ");

            $houseFundContributions = self::fetchFundContributions($pdo, 'house_fund_contributions');
            $honeymoonFundContributions = self::fetchFundContributions($pdo, 'honeymoon_fund_contributions');
        } catch (Exception $error) {
            $loadError = $error->getMessage();
        }

        return [
            'overview' => GiftOverview::fromSources(
                registryPurchases: $registryPurchases,
                manualGifts: $manualGifts,
                houseFundContributions: $houseFundContributions,
                honeymoonFundContributions: $honeymoonFundContributions,
            ),
            'loadError' => $loadError,
        ];
    }

    /**
     * @param 'house_fund_contributions'|'honeymoon_fund_contributions' $table
     * @return list<FundContribution>
     */
    private static function fetchFundContributions(PDO $pdo, string $table): array
    {
        /** @var list<FundContribution> $contributions */
        $contributions = self::fetchRows($pdo, "
            SELECT id, amount, contributor_name, created_at,
                   thank_you_written, thank_you_written_at,
                   thank_you_sent, thank_you_sent_at
            FROM $table
            ORDER BY (thank_you_written AND thank_you_sent) ASC,
                     (contributor_name IS NULL OR contributor_name = '') ASC,
                     LOWER(contributor_name) ASC,
                     created_at DESC
        ");
        return $contributions;
    }

    /**
     * @param non-empty-string $sql
     * @return array<mixed>
     */
    private static function fetchRows(PDO $pdo, string $sql): array
    {
        $statement = $pdo->query($sql);
        if ($statement === false) {
            $details = $pdo->errorInfo()[2] ?? null;
            throw new RuntimeException(is_string($details) ? $details : 'Could not read Gift overview source');
        }
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
}
