<?php

declare(strict_types=1);

namespace App\Payment;

use App\Runtime\Databases;
use App\Runtime\Service;
use Doctrine\DBAL\Connection;

final readonly class Ledger
{
    public function __construct(private Databases $databases)
    {
    }

    public function charge(Connection $database, string $shopId, string $orderId, int $amountCents): void
    {
        $database->insert('entries', ['shop_id' => $shopId, 'order_id' => $orderId, 'amount_cents' => $amountCents]);
    }

    public function refund(Connection $database, string $shopId, string $orderId): bool
    {
        return 0 < $database->executeStatement(
            'INSERT INTO entries (shop_id, order_id, amount_cents)
             SELECT ?, ?, -SUM(amount_cents) FROM entries WHERE shop_id = ? AND order_id = ? HAVING SUM(amount_cents) > 0',
            [$shopId, $orderId, $shopId, $orderId],
        );
    }

    /** @return array<string, array{charged: int, refunded: int}> */
    public function byOrder(string $shopId): array
    {
        $result = [];
        $rows = $this->databases->of(Service::Payment)->fetchAllAssociative(
            'SELECT order_id, SUM(MAX(amount_cents, 0)) AS charged, SUM(MAX(-amount_cents, 0)) AS refunded FROM entries WHERE shop_id = ? GROUP BY order_id',
            [$shopId],
        );
        foreach ($rows as $row) {
            $result[(string) $row['order_id']] = ['charged' => (int) $row['charged'], 'refunded' => (int) $row['refunded']];
        }

        return $result;
    }
}
