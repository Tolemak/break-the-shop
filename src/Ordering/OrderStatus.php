<?php

declare(strict_types=1);

namespace App\Ordering;

enum OrderStatus: string
{
    case Placed = 'placed';
    case StockReserved = 'stock_reserved';
    case Paid = 'paid';
    case Completed = 'completed';
    case Compensating = 'compensating';
    case Cancelled = 'cancelled';

    public function isFinal(): bool
    {
        return self::Completed === $this || self::Cancelled === $this;
    }
}
