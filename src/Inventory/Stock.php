<?php

declare(strict_types=1);

namespace App\Inventory;

use App\Lab\Shop;
use App\Runtime\Databases;
use App\Runtime\Service;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class Stock
{
    public function __construct(private Databases $databases)
    {
    }

    public function reserve(Connection $database, Shop $shop, string $orderId, int $quantity): bool
    {
        return 1 === $database->executeStatement(
            'INSERT INTO reservations (shop_id, order_id, quantity)
             SELECT :shop, :order, :quantity
             WHERE (SELECT COALESCE(SUM(quantity), 0) FROM reservations WHERE shop_id = :shop) + :quantity <= :stock',
            ['shop' => $shop->id, 'order' => $orderId, 'quantity' => $quantity, 'stock' => $shop->stock],
            ['quantity' => ParameterType::INTEGER, 'stock' => ParameterType::INTEGER],
        );
    }

    public function add(Connection $database, string $shopId, string $orderId, int $quantity): void
    {
        $database->insert('reservations', ['shop_id' => $shopId, 'order_id' => $orderId, 'quantity' => $quantity]);
    }

    public function release(Connection $database, string $shopId, string $orderId): bool
    {
        return 0 < $database->executeStatement('DELETE FROM reservations WHERE shop_id = ? AND order_id = ?', [$shopId, $orderId]);
    }

    /** @return array<string, int> */
    public function byOrder(string $shopId): array
    {
        $rows = $this->databases->of(Service::Inventory)->fetchAllKeyValue(
            'SELECT order_id, SUM(quantity) FROM reservations WHERE shop_id = ? GROUP BY order_id',
            [$shopId],
        );

        return array_map(intval(...), $rows);
    }
}
