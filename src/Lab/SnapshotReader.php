<?php

declare(strict_types=1);

namespace App\Lab;

use App\Inventory\Stock;
use App\Ordering\Bursts;
use App\Ordering\Orders;
use App\Ordering\OrderStatus;
use App\Ordering\SagaJournal;
use App\Payment\Breaker;
use App\Payment\Ledger;
use App\Runtime\Parking;

final readonly class SnapshotReader
{
    public function __construct(
        private Orders $orders,
        private Bursts $bursts,
        private SagaJournal $journal,
        private Stock $stock,
        private Ledger $ledger,
        private Breaker $breaker,
        private Parking $parking,
        private Timeline $timeline,
        private Deliveries $deliveries,
    ) {
    }

    /** @return array<string, mixed>|null */
    public function trace(Shop $shop, string $orderId): ?array
    {
        foreach ($this->read($shop, \PHP_INT_MAX)['orders'] as $order) {
            if ($order['id'] === $orderId) {
                return [
                    'order' => $order,
                    'spans' => $this->deliveries->ofOrder($shop->id, $orderId),
                    'saga' => $this->journal->ofOrder($shop->id, $orderId),
                ];
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function read(Shop $shop, int $after): array
    {
        $shopId = $shop->id;
        $events = $this->timeline->since($shopId, $after);
        $placed = $this->orders->ofShop($shopId);
        // Between the orders and the ledger: a copy that ends during the read is then still running here or already charged there.
        $metrics = $this->deliveries->metrics($shopId);
        $known = array_flip(array_map(static fn (array $row): string => $row['order']->id, $placed));
        $reservations = array_intersect_key($this->stock->byOrder($shopId), $known);
        $payments = array_intersect_key($this->ledger->byOrder($shopId), $known);
        $orders = [];
        $sold = $completedQuantity = $expected = 0;
        $settled = true;
        foreach ($placed as ['order' => $order, 'createdAt' => $createdAt]) {
            $payment = $payments[$order->id] ?? ['charged' => 0, 'refunded' => 0];
            $orders[] = [
                'id' => $order->id,
                'number' => $order->number,
                'quantity' => $order->quantity,
                'totalCents' => $order->totalCents,
                'status' => $order->status->value,
                'reason' => $order->reason?->value,
                'chargedCents' => $payment['charged'],
                'refundedCents' => $payment['refunded'],
                'createdAt' => $createdAt,
            ];
            $settled = $settled && $order->status->isFinal();
            if (OrderStatus::Completed === $order->status) {
                $sold += $reservations[$order->id] ?? 0;
                $completedQuantity += $order->quantity;
                $expected += $order->totalCents;
            }
        }
        $held = array_sum($reservations);
        $charged = array_sum(array_column($payments, 'charged'));
        $refunded = array_sum(array_column($payments, 'refunded'));

        return [
            'id' => $shopId,
            'faults' => $shop->faults,
            'product' => ['priceCents' => Shops::PRICE_CENTS, 'currency' => 'PLN'],
            'stock' => [
                'initial' => $shop->stock,
                'available' => max(0, $shop->stock - $held),
                'reserved' => $held - $sold,
                'sold' => $sold,
                'oversold' => max(0, $held - $shop->stock),
            ],
            'ledger' => ['chargedCents' => $charged, 'refundedCents' => $refunded, 'expectedCents' => $expected],
            'consistent' => $charged - $refunded === $expected && $held === $completedQuantity && $held <= $shop->stock,
            'settled' => $settled,
            'orders' => $orders,
            'events' => $events,
            'cursor' => [] === $events ? $after : (int) $events[array_key_last($events)]['seq'],
            'metrics' => $metrics,
            'bank' => $this->breaker->read($shopId, $shop->faults->breaker),
            'bursts' => $this->bursts->ofShop($shopId),
            'parked' => $this->parking->ofShop($shopId),
        ];
    }
}
