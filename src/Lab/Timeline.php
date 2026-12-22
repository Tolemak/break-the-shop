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
            static fn (array $row): array => ['seq' => (int) $row['seq'], ...json_decode((string) $row['entry'], true, flags: \JSON_THROW_ON_ERROR)],
            $rows,
        );
    }

    /** @param array<string, string|int|null> $details */
    private function add(string $shopId, EventKind $kind, Service $service, string $message, string $orderId, int $orderNumber, array $details): void
    {
        $entry = $details + [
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
        $this->databases->lab()->insert('timeline', ['shop_id' => $shopId, 'entry' => json_encode($entry, \JSON_THROW_ON_ERROR)]);
    }
}
