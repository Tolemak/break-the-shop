<?php

declare(strict_types=1);

namespace App\Ordering;

use App\Lab\Shop;
use App\Lab\Shops;
use App\Lab\Timeline;
use App\Messages\Message;
use App\Runtime\Databases;
use App\Runtime\Outbox;
use App\Runtime\Service;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

final readonly class Orders
{
    public const int LIMIT = 60;
    public const int MAX_OPEN = 5;

    public function __construct(private Databases $databases, private Outbox $outbox, private Timeline $timeline, private SagaJournal $journal)
    {
    }

    /** @return list<Order> the orders that were let in */
    public function place(Shop $shop, int $quantity, int $size = 1, ?string $burstId = null): array
    {
        $orders = $commands = [];
        for ($index = 0; $index < $size; ++$index) {
            $order = $this->accept($shop, $quantity, $burstId, $commands);
            if (null === $order) {
                break;
            }
            $orders[] = $order;
        }
        $this->announce($orders, $commands);

        return $orders;
    }

    /**
     * @return string|null the id of the order this key belongs to, null when the order was turned away
     *
     * @throws KeyReused when the key belongs to an order for another quantity
     */
    public function placeOnce(Shop $shop, int $quantity, string $key): ?string
    {
        $commands = [];
        [$orderId, $order] = $this->databases->of(Service::Ordering)->transactional(function (Connection $database) use ($shop, $quantity, $key, &$commands): array {
            $id = Uuid::v7()->toRfc4122();
            $claimed = $database->executeStatement(
                'INSERT INTO order_keys (shop_id, idempotency_key, order_id, quantity) VALUES (?, ?, ?, ?) ON CONFLICT DO NOTHING',
                [$shop->id, $key, $id, $quantity],
            );
            $owner = ['shop_id' => $shop->id, 'idempotency_key' => $key];
            if (1 !== $claimed) {
                $known = $database->fetchAssociative('SELECT order_id, quantity FROM order_keys WHERE shop_id = :shop_id AND idempotency_key = :idempotency_key', $owner);
                if (false === $known || (int) $known['quantity'] !== $quantity) {
                    throw new KeyReused();
                }

                return [(string) $known['order_id'], null];
            }
            $order = $this->accept($shop, $quantity, null, $commands, $id);
            if (null === $order) {
                $database->delete('order_keys', $owner);
            }

            return [$order?->id, $order];
        });
        if (null !== $order) {
            $this->announce([$order], $commands);
        }

        return $orderId;
    }

    public function isFull(Shop $shop): bool
    {
        return self::LIMIT <= (int) $this->databases->of(Service::Ordering)->fetchOne(
            'SELECT COUNT(*) FROM orders WHERE shop_id = ?',
            [$shop->id],
        );
    }

    /**
     * @param list<Order>   $orders
     * @param list<Message> $commands
     */
    private function announce(array $orders, array $commands): void
    {
        foreach ($orders as $order) {
            $this->timeline->status($order->shopId, $order->id, $order->number, $order->status);
        }
        $this->outbox->publishOrLeave(Service::Ordering, $commands);
    }

    /** @param list<Message> $commands */
    private function accept(Shop $shop, int $quantity, ?string $burstId, array &$commands, ?string $id = null): ?Order
    {
        $id ??= Uuid::v7()->toRfc4122();
        $accepted = $this->databases->of(Service::Ordering)->transactional(function (Connection $database) use ($shop, $quantity, $burstId, $id): ?array {
            $inserted = $database->executeStatement(
                'INSERT INTO orders (id, shop_id, number, quantity, total_cents, status, burst_id, created_at)
                 SELECT ?, ?, COALESCE(MAX(number), 0) + 1, ?, ?, ?, ?, ? FROM orders WHERE shop_id = ?
                 HAVING COUNT(*) < CAST(? AS INTEGER) AND COUNT(*) - COUNT(finished_at) < CAST(? AS INTEGER)',
                [
                    $id, $shop->id, $quantity, $quantity * Shops::PRICE_CENTS, OrderStatus::Placed->value, $burstId,
                    new \DateTimeImmutable()->format(\DateTimeInterface::RFC3339_EXTENDED), $shop->id,
                    self::LIMIT, $shop->faults->admission ? self::MAX_OPEN : self::LIMIT,
                ],
            );
            $order = 1 === $inserted ? $this->find($database, $id) : null;
            if (null === $order) {
                return null;
            }
            $command = $order->start();
            $this->journal->add($database, $order, null, 'PlaceOrder', [$command]);
            $this->outbox->store(Service::Ordering, [$command]);

            return [$order, $command];
        });
        if (null === $accepted) {
            return null;
        }
        $commands[] = $accepted[1];

        return $accepted[0];
    }

    public function find(Connection $database, string $id): ?Order
    {
        $row = $database->fetchAssociative('SELECT * FROM orders WHERE id = ?', [$id]);

        return false === $row ? null : new Order(
            (string) $row['id'],
            (string) $row['shop_id'],
            (int) $row['number'],
            (int) $row['quantity'],
            (int) $row['total_cents'],
            OrderStatus::from((string) $row['status']),
            null === $row['reason'] ? null : CancelReason::from((string) $row['reason']),
        );
    }

    public function save(Connection $database, Order $order): void
    {
        $database->update('orders', [
            'status' => $order->status->value,
            'reason' => $order->reason?->value,
            'finished_at' => $order->status->isFinal() ? (int) (microtime(true) * 1000) : null,
        ], ['id' => $order->id]);
    }

    /** @return list<array{order: Order, createdAt: string}> */
    public function ofShop(string $shopId): array
    {
        $database = $this->databases->of(Service::Ordering);
        $orders = [];
        foreach ($database->fetchAllAssociative('SELECT id, created_at FROM orders WHERE shop_id = ? ORDER BY number DESC', [$shopId]) as $row) {
            $order = $this->find($database, (string) $row['id']);
            if (null !== $order) {
                $orders[] = ['order' => $order, 'createdAt' => (string) $row['created_at']];
            }
        }

        return $orders;
    }
}
