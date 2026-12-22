<?php

declare(strict_types=1);

namespace App\Lab;

use App\Runtime\Databases;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Uid\Uuid;

final readonly class Shops
{
    public const int MAX_STOCK = 20;
    public const int PRICE_CENTS = 4900;
    private const int GRACE_SECONDS = 600;

    public function __construct(private Databases $databases, #[Autowire('%shop.lifetime_seconds%')] private int $lifetime)
    {
    }

    public function open(int $stock = self::MAX_STOCK): Shop
    {
        $this->removeExpired();
        $shop = new Shop(Uuid::v4()->toRfc4122(), new Faults(), $stock);
        $this->databases->lab()->insert('shops', [
            'id' => $shop->id,
            'faults' => json_encode($shop->faults, \JSON_THROW_ON_ERROR),
            'stock' => $stock,
            'created_at' => time(),
        ]);

        return $shop;
    }

    public function find(string $shopId): ?Shop
    {
        $row = $this->databases->lab()->fetchAssociative('SELECT faults, stock FROM shops WHERE id = ? AND created_at > ?', [$shopId, time() - $this->lifetime]);
        $faults = false === $row ? null : Faults::fromInput(json_decode((string) $row['faults'], true));

        return false === $row || null === $faults ? null : new Shop($shopId, $faults, (int) $row['stock']);
    }

    public function setFaults(string $shopId, Faults $faults): void
    {
        $this->databases->lab()->update('shops', ['faults' => json_encode($faults, \JSON_THROW_ON_ERROR)], ['id' => $shopId]);
    }

    public function removeExpired(): int
    {
        $ids = $this->databases->lab()->fetchFirstColumn('SELECT id FROM shops WHERE created_at <= ? LIMIT 20', [time() - $this->lifetime - self::GRACE_SECONDS]);
        foreach ($ids as $id) {
            $this->databases->forget((string) $id);
        }

        return \count($ids);
    }
}
