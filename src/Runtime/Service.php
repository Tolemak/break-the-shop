<?php

declare(strict_types=1);

namespace App\Runtime;

use App\Lab\Faults;

enum Service: string
{
    private const string POOL = '_pool';

    case Ordering = 'ordering';
    case Inventory = 'inventory';
    case Payment = 'payment';
    case Shipping = 'shipping';

    public static function ofTransport(string $name): ?self
    {
        return self::tryFrom(str_replace(self::POOL, '', $name));
    }

    public function transport(int $consumers): string
    {
        $scales = self::Inventory === $this || self::Payment === $this;

        return $this->value.($scales && Faults::POOL === $consumers ? self::POOL : '');
    }
}
