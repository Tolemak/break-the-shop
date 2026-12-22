<?php

declare(strict_types=1);

namespace App\Ordering;

enum CancelReason: string
{
    case OutOfStock = 'out_of_stock';
    case InventoryDown = 'inventory_down';
    case PaymentDown = 'payment_down';
    case ShippingDown = 'shipping_down';
}
