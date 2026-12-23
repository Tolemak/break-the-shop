<?php

declare(strict_types=1);

namespace App\Ordering;

use App\Lab\Shop;
use App\Runtime\Databases;
use App\Runtime\Service;
use Symfony\Component\Uid\Uuid;

final readonly class Bursts
{
    private const int SHOWN = 5;

    public function __construct(private Databases $databases, private Orders $orders)
    {
    }

    /** @return array<string, mixed>|null null when the shop is full */
    public function run(Shop $shop, int $size, int $quantity): ?array
    {
        $id = Uuid::v7()->toRfc4122();
        $startedAt = (int) (microtime(true) * 1000);
        $accepted = \count($this->orders->place($shop, $quantity, $size, $id));
        if (0 === $accepted && $this->orders->isFull($shop)) {
            return null;
        }
        $this->databases->of(Service::Ordering)->insert('bursts', [
            'id' => $id,
            'shop_id' => $shop->id,
            'size' => $size,
            'accepted' => $accepted,
            'consumers' => $shop->faults->consumers,
            'breaker' => (int) $shop->faults->breaker,
            'started_at' => $startedAt,
        ]);

        return [
            'id' => $id,
            'size' => $size,
            'accepted' => $accepted,
            'consumers' => $shop->faults->consumers,
            'breaker' => $shop->faults->breaker,
            'durationMs' => 0 === $accepted ? 0 : null,
        ];
    }

    /** @return list<array<string, mixed>> */
    public function ofShop(string $shopId): array
    {
        $rows = $this->databases->of(Service::Ordering)->fetchAllAssociative(
            'SELECT b.*, COUNT(o.finished_at) AS finished, MAX(o.finished_at) AS finished_at
             FROM bursts b LEFT JOIN orders o ON o.shop_id = b.shop_id AND o.burst_id = b.id
             WHERE b.shop_id = ? GROUP BY b.id ORDER BY b.started_at DESC, b.id DESC LIMIT '.self::SHOWN,
            [$shopId],
        );

        return array_map(static fn (array $row): array => [
            'id' => $row['id'],
            'size' => (int) $row['size'],
            'accepted' => (int) $row['accepted'],
            'consumers' => (int) $row['consumers'],
            'breaker' => 1 === (int) $row['breaker'],
            'durationMs' => match (true) {
                0 === (int) $row['accepted'] => 0,
                (int) $row['finished'] === (int) $row['accepted'] => (int) $row['finished_at'] - (int) $row['started_at'],
                default => null,
            },
        ], $rows);
    }
}
