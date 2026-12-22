<?php

declare(strict_types=1);

namespace App\Ordering;

use App\Messages\ChargePayment;
use App\Messages\CreateShipment;
use App\Messages\Message;
use App\Messages\PaymentCharged;
use App\Messages\PaymentRefunded;
use App\Messages\RefundPayment;
use App\Messages\ReleaseStock;
use App\Messages\ReserveStock;
use App\Messages\ShipmentCreated;
use App\Messages\StepFailed;
use App\Messages\StockRejected;
use App\Messages\StockReleased;
use App\Messages\StockReserved;

final class Order
{
    public function __construct(
        public readonly string $id,
        public readonly string $shopId,
        public readonly int $number,
        public readonly int $quantity,
        public readonly int $totalCents,
        public private(set) OrderStatus $status = OrderStatus::Placed,
        public private(set) ?CancelReason $reason = null,
    ) {
    }

    public function start(): Message
    {
        return ReserveStock::about($this->shopId, $this->id, $this->number, $this->quantity, $this->totalCents);
    }

    /** @return list<Message>|null the next commands, or null when the reply no longer matters */
    public function on(Message $reply): ?array
    {
        return match (true) {
            $reply instanceof StockReserved && OrderStatus::Placed === $this->status => $this->move(OrderStatus::StockReserved, ChargePayment::after($reply)),
            $reply instanceof StockRejected && OrderStatus::Placed === $this->status => $this->cancel(CancelReason::OutOfStock),
            $reply instanceof PaymentCharged && OrderStatus::StockReserved === $this->status => $this->move(OrderStatus::Paid, CreateShipment::after($reply)),
            $reply instanceof ShipmentCreated && OrderStatus::Paid === $this->status => $this->move(OrderStatus::Completed),
            $reply instanceof StepFailed => $this->undo($reply),
            $reply instanceof PaymentRefunded && OrderStatus::Compensating === $this->status => [ReleaseStock::after($reply)],
            $reply instanceof StockReleased && OrderStatus::Compensating === $this->status => $this->move(OrderStatus::Cancelled),
            default => null,
        };
    }

    /** @return list<Message>|null */
    private function undo(StepFailed $failure): ?array
    {
        switch ($this->status) {
            case OrderStatus::Placed:
                return $this->cancel(CancelReason::InventoryDown);
            case OrderStatus::StockReserved:
                $this->reason = CancelReason::PaymentDown;

                return $this->move(OrderStatus::Compensating, ReleaseStock::after($failure));
            case OrderStatus::Paid:
                $this->reason = CancelReason::ShippingDown;

                return $this->move(OrderStatus::Compensating, RefundPayment::after($failure));
            default:
                return null;
        }
    }

    /** @return list<Message> */
    private function cancel(CancelReason $reason): array
    {
        $this->reason = $reason;

        return $this->move(OrderStatus::Cancelled);
    }

    /** @return list<Message> */
    private function move(OrderStatus $status, Message ...$commands): array
    {
        $this->status = $status;

        return array_values($commands);
    }
}
