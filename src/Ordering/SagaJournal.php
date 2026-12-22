<?php

declare(strict_types=1);

namespace App\Ordering;

use App\Messages\Message;
use App\Runtime\Databases;
use App\Runtime\Service;
use Doctrine\DBAL\Connection;

final readonly class SagaJournal
{
    public function __construct(private Databases $databases)
    {
    }

    /** @param list<Message> $commands */
    public function add(Connection $database, Order $order, ?OrderStatus $from, string $trigger, array $commands): void
    {
        $database->insert('saga_steps', [
            'shop_id' => $order->shopId,
            'order_id' => $order->id,
            'at' => (int) (microtime(true) * 1000),
            'trigger_name' => $trigger,
            'from_status' => $from?->value,
            'to_status' => $order->status->value,
            'commands' => json_encode(array_map(static fn (Message $command): string => $command::name(), $commands), \JSON_THROW_ON_ERROR),
        ]);
    }

    /** @return list<array<string, mixed>> */
    public function ofOrder(string $shopId, string $orderId): array
    {
        $rows = $this->databases->of(Service::Ordering)->fetchAllAssociative(
            'SELECT * FROM saga_steps WHERE shop_id = ? AND order_id = ? ORDER BY id',
            [$shopId, $orderId],
        );

        return array_map(static fn (array $row): array => [
            'at' => (int) $row['at'],
            'trigger' => $row['trigger_name'],
            'from' => $row['from_status'],
            'to' => $row['to_status'],
            'commands' => json_decode((string) $row['commands'], true, flags: \JSON_THROW_ON_ERROR),
        ], $rows);
    }
}
