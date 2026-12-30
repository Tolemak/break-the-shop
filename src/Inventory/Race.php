<?php

declare(strict_types=1);

namespace App\Inventory;

use App\Runtime\Databases;
use App\Runtime\Service;

final readonly class Race
{
    private const int STEP_MS = 50;

    /** @param (\Closure(int): void)|null $sleep takes microseconds, usleep by default */
    public function __construct(
        private Databases $databases,
        private ?\Closure $sleep = null,
    ) {
    }

    /** Holds an order that has read the stock until another order of the shop has read it too, or the limit passes */
    public function meet(string $shopId, string $orderId, int $limitMs): void
    {
        $sleep = $this->sleep ?? usleep(...);
        $now = (int) (microtime(true) * 1000);
        $this->databases->of(Service::Inventory)->insert('stock_reads', ['shop_id' => $shopId, 'order_id' => $orderId, 'read_at' => $now]);
        for ($waited = 0; $waited < $limitMs && !$this->hasRival($shopId, $orderId, $now - $limitMs); $waited += self::STEP_MS) {
            $sleep(1000 * self::STEP_MS);
        }
    }

    private function hasRival(string $shopId, string $orderId, int $since): bool
    {
        return false !== $this->databases->of(Service::Inventory)->fetchOne(
            'SELECT 1 FROM stock_reads WHERE shop_id = ? AND order_id <> ? AND read_at > ? LIMIT 1',
            [$shopId, $orderId, $since],
        );
    }
}
