<?php

declare(strict_types=1);

namespace App\Lab;

final readonly class Shop
{
    public function __construct(public string $id, public Faults $faults, public int $stock)
    {
    }
}
