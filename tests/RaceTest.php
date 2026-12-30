<?php

declare(strict_types=1);

namespace App\Tests;

use App\Inventory\InventoryHandler;
use App\Inventory\Race;
use App\Inventory\Stock;
use App\Messages\ReserveStock;
use App\Runtime\Databases;
use App\Runtime\MessageRunner;
use App\Runtime\Service;
use PHPUnit\Framework\Attributes\TestWith;

final class RaceTest extends ShopTestCase
{
    /** @var list<int> */
    private array $pauses = [];

    public function testTheWaitEndsWhenAnotherOrderReadsTheStock(): void
    {
        $second = function (): void {
            if (3 === \count($this->pauses)) {
                $this->race()->meet('shop', 'second', 1200);
            }
        };
        $this->race($second)->meet('shop', 'first', 1200);

        self::assertCount(3, $this->pauses);
    }

    public function testTheWaitHasALimit(): void
    {
        $this->race()->meet('shop', 'first', 1200);

        self::assertSame(1_200_000, array_sum($this->pauses));
    }

    public function testOnlyAFreshReadInTheSameShopCounts(): void
    {
        $this->race()->meet('other', 'first', 1200);
        $this->race()->meet('shop', 'first', 1200);
        self::assertSame(2_400_000, array_sum($this->pauses));

        $this->databases()->of(Service::Inventory)->executeStatement('UPDATE stock_reads SET read_at = read_at - 1300');
        $this->race()->meet('shop', 'second', 1200);
        self::assertSame(3_600_000, array_sum($this->pauses));
    }

    public function testTheReadsAreRemovedWithTheShop(): void
    {
        $this->race()->meet('one', 'first', 1200);
        $this->race()->meet('two', 'first', 1200);
        $this->databases()->forget('one');

        self::assertSame(['two'], $this->databases()->of(Service::Inventory)->fetchFirstColumn('SELECT shop_id FROM stock_reads'));
    }

    public function testTwoWorkersSellTheLastPieceTwice(): void
    {
        $shop = $this->api('POST', '', ['stock' => 1], 201)['id'];
        $this->breakShop($shop, atomicStock: false, consumers: 3);
        $second = function () use ($shop): void {
            $this->reserve($this->race(), $shop, 'second');
        };
        $this->reserve($this->race($second), $shop, 'first');

        self::assertCount(1, $this->pauses);
        self::assertSame(['first' => 1, 'second' => 1], $this->sorted($shop));
    }

    #[TestWith([true, 3])]
    #[TestWith([false, 1])]
    public function testNobodyWaitsWithoutARace(bool $atomic, int $consumers): void
    {
        $shop = $this->openShop();
        $this->breakShop($shop, atomicStock: $atomic, consumers: $consumers);
        $this->reserve($this->race(), $shop, 'first');

        self::assertSame([], $this->pauses);
        self::assertSame(['first' => 1], $this->sorted($shop));
    }

    public function testAnOrderWithoutStockIsRefusedAtOnce(): void
    {
        $shop = $this->api('POST', '', ['stock' => 1], 201)['id'];
        $this->reserve($this->race(), $shop, 'first');
        $this->breakShop($shop, atomicStock: false, consumers: 3);
        $this->reserve($this->race(), $shop, 'second');

        self::assertSame([], $this->pauses);
        self::assertSame(['first' => 1], $this->sorted($shop));
    }

    /**
     * Has its own connection, like a worker in its own container.
     *
     * @param (\Closure(): void)|null $meanwhile
     */
    private function race(?\Closure $meanwhile = null): Race
    {
        $directory = static::getContainer()->getParameter('shop.data_dir');
        self::assertIsString($directory);

        return new Race(new Databases($directory), function (int $microseconds) use ($meanwhile): void {
            $this->pauses[] = $microseconds;
            if (null !== $meanwhile) {
                $meanwhile();
            }
        });
    }

    private function reserve(Race $race, string $shop, string $order): void
    {
        $handler = new InventoryHandler($this->service(MessageRunner::class), $this->service(Stock::class), $race, 1200);
        $handler->reserve(ReserveStock::about($shop, $order, 1, 1, 4900));
    }

    /** @return array<string, int> */
    private function sorted(string $shop): array
    {
        $reserved = $this->service(Stock::class)->byOrder($shop);
        ksort($reserved);

        return $reserved;
    }
}
