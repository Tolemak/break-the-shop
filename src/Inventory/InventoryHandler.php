<?php

declare(strict_types=1);

namespace App\Inventory;

use App\Lab\Faults;
use App\Lab\Shop;
use App\Messages\ReleaseStock;
use App\Messages\ReserveStock;
use App\Messages\StockRejected;
use App\Messages\StockReleased;
use App\Messages\StockReserved;
use App\Runtime\MessageRunner;
use App\Runtime\Outcome;
use App\Runtime\Service;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class InventoryHandler
{
    public function __construct(private MessageRunner $runner, private Stock $stock, private Race $race, #[Autowire('%shop.race_ms%')] private int $raceMs)
    {
    }

    #[AsMessageHandler]
    public function reserve(ReserveStock $command): void
    {
        $this->runner->run(
            Service::Inventory,
            $command,
            /** @param (\Closure(Connection): bool)|null $reserve */
            static fn (Connection $database, ?\Closure $reserve): Outcome => null !== $reserve && $reserve($database)
                ? Outcome::changed(StockReserved::after($command))
                : Outcome::unchanged(StockRejected::after($command)),
            fn (Shop $shop): \Closure => $shop->faults->atomicStock
                ? fn (Connection $database): bool => $this->stock->reserve($database, $shop, $command->orderId, $command->quantity)
                : $this->checkThenReserve($shop, $command),
        );
    }

    #[AsMessageHandler]
    public function release(ReleaseStock $command): void
    {
        $this->runner->run(Service::Inventory, $command, fn (Connection $database): Outcome => $this->stock->release($database, $command->shopId, $command->orderId)
            ? Outcome::changed(StockReleased::after($command))
            : Outcome::unchanged(StockReleased::after($command)));
    }

    /** @return \Closure(Connection): bool */
    private function checkThenReserve(Shop $shop, ReserveStock $command): \Closure
    {
        $enough = $shop->stock - array_sum($this->stock->byOrder($shop->id)) >= $command->quantity;
        if ($enough && Faults::POOL === $shop->faults->consumers) {
            $this->race->meet($shop->id, $command->orderId, $this->raceMs);
        }

        return function (Connection $database) use ($shop, $command, $enough): bool {
            if ($enough) {
                $this->stock->add($database, $shop->id, $command->orderId, $command->quantity);
            }

            return $enough;
        };
    }
}
