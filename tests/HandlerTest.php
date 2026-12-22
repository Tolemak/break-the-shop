<?php

declare(strict_types=1);

namespace App\Tests;

use App\Inventory\InventoryHandler;
use App\Inventory\Stock;
use App\Messages\ReleaseStock;
use App\Messages\ReserveStock;

final class HandlerTest extends ShopTestCase
{
    public function testReservesAndReleasesStock(): void
    {
        $shop = $this->openShop();
        $handler = $this->service(InventoryHandler::class);
        $handler->reserve(ReserveStock::about($shop, 'order', 1, 2, 9800));
        self::assertSame(['order' => 2], $this->service(Stock::class)->byOrder($shop));
        $handler->release(ReleaseStock::about($shop, 'order', 1, 2, 9800));
        self::assertSame([], $this->service(Stock::class)->byOrder($shop));
    }
}
