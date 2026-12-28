<?php

declare(strict_types=1);

namespace Wedding;

use DomainException;
use OutOfBoundsException;
use PDO;

final class AdminRegistryPurchases
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function markPurchased(int $id, string $name, string $message): void
    {
        $name = trim($name);
        $message = mb_substr(trim($message), 0, 2000);
        $this->writePurchase([$id], true, $name !== '' ? $name : null, $message !== '' ? $message : null);
    }

    public function togglePurchased(int $id): bool
    {
        $purchased = $this->purchasedState($id);
        if ($purchased === null) {
            return false;
        }
        $this->writePurchase([$id], !$purchased);
        return true;
    }

    /**
     * Count positive submissions, including duplicate and missing IDs.
     *
     * @param array<int> $ids
     */
    public function bulkMarkAvailable(array $ids): int
    {
        $selected = array_values(array_filter($ids, static fn (int $id): bool => $id > 0));
        if ($selected !== []) {
            $this->writePurchase($selected, false);
        }
        return count($selected);
    }

    public function unmark(int $id): void
    {
        if ($this->requirePurchasedState($id)) {
            $this->writePurchase([$id], false);
        }
    }

    public function editPurchaser(int $id, string $name): string
    {
        if (!$this->requirePurchasedState($id)) {
            throw new DomainException('Item is not currently marked as purchased');
        }
        $name = mb_substr(trim($name), 0, 255);
        // Recent Purchases uses updated_at for ordering. A correction must keep its place.
        $update = $this->pdo->prepare('UPDATE registry_items SET purchased_by = ?, updated_at = updated_at WHERE id = ?');
        $update->execute([$name !== '' ? $name : null, $id]);
        return $name;
    }

    private function requirePurchasedState(int $id): bool
    {
        return $this->purchasedState($id) ?? throw new OutOfBoundsException('Item not found');
    }

    /** Only a missing row returns null. A NULL flag means available. */
    private function purchasedState(int $id): ?bool
    {
        $select = $this->pdo->prepare('SELECT purchased FROM registry_items WHERE id = ?');
        $select->execute([$id]);
        $row = $select->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : (bool) $row['purchased'];
    }

    /** @param non-empty-list<int> $ids */
    private function writePurchase(array $ids, bool $purchased, ?string $name = null, ?string $message = null): void
    {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $update = $this->pdo->prepare("
            UPDATE registry_items
            SET purchased = ?, purchased_by = ?, purchase_message = ?
            WHERE id IN ($placeholders)
        ");
        $update->execute([(int) $purchased, $name, $message, ...$ids]);
    }
}
