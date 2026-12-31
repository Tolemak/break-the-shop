<?php

declare(strict_types=1);

namespace App\Lab;

use App\Messages\Message;
use App\Ordering\OrderStatus;
use App\Runtime\Databases;
use App\Runtime\Service;

final readonly class Timeline
{
    private const int PAGE = 200;

    public function __construct(private Databases $databases)
    {
    }

    public function message(EventKind $kind, Service $service, Message $message, ?Service $target = null, ?int $attempt = null, ?int $delayMs = null): void
    {
        $this->add($message->shopId, $kind, $service, $message::name(), $message->orderId, $message->orderNumber, [
            'target' => $target?->value,
            'messageId' => $message->messageId,
            'attempt' => $attempt,
            'delayMs' => $delayMs,
        ]);
    }

    public function published(Service $sender, Message $message, string $deliveryId, ?int $delayMs): void
    {
        $entry = $this->entry(EventKind::Published, $sender, $message::name(), $message->orderId, $message->orderNumber, [
            'target' => $message::recipient()->value,
            'messageId' => $message->messageId,
            'delayMs' => $delayMs,
            'deliveryId' => $deliveryId,
        ]);
        $this->databases->lab()->executeStatement(
            'INSERT INTO timeline (shop_id, entry) SELECT ?, ? WHERE NOT EXISTS (SELECT 1 FROM timeline WHERE shop_id = ? AND json_extract(entry, \'$.deliveryId\') = ?)',
            [$message->shopId, json_encode($entry, \JSON_THROW_ON_ERROR), $message->shopId, $deliveryId],
        );
    }

    public function status(string $shopId, string $orderId, int $orderNumber, OrderStatus $status): void
    {
        $this->add($shopId, EventKind::OrderStatus, Service::Ordering, 'OrderStatus', $orderId, $orderNumber, ['status' => $status->value]);
    }

    /** @return list<array<string, mixed>> */
    public function since(string $shopId, int $after): array
    {
        $rows = $this->databases->lab()->fetchAllAssociative(
            'SELECT seq, entry FROM timeline WHERE shop_id = ? AND seq > ? ORDER BY seq LIMIT '.self::PAGE,
            [$shopId, $after],
        );

        return array_map(
            static fn (array $row): array => ['seq' => (int) $row['seq'], ...array_diff_key(json_decode((string) $row['entry'], true, flags: \JSON_THROW_ON_ERROR), ['deliveryId' => null])],
            $rows,
        );
    }

    /** @param array<string, string|int|null> $details */
    private function add(string $shopId, EventKind $kind, Service $service, string $message, string $orderId, int $orderNumber, array $details): void
    {
        $entry = $this->entry($kind, $service, $message, $orderId, $orderNumber, $details);
        $this->databases->lab()->insert('timeline', ['shop_id' => $shopId, 'entry' => json_encode($entry, \JSON_THROW_ON_ERROR)]);
    }

    /**
     * @param array<string, string|int|null> $details
     *
     * @return array<string, string|int|null>
     */
    private function entry(EventKind $kind, Service $service, string $message, string $orderId, int $orderNumber, array $details): array
    {
        return $details + [
            'at' => new \DateTimeImmutable()->format(\DateTimeInterface::RFC3339_EXTENDED),
            'kind' => $kind->value,
            'service' => $service->value,
            'target' => null,
            'message' => $message,
            'messageId' => null,
            'orderId' => $orderId,
            'orderNumber' => $orderNumber,
            'attempt' => null,
            'delayMs' => null,
            'status' => null,
        ];
    }
}
