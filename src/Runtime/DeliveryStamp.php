<?php

declare(strict_types=1);

namespace App\Runtime;

use Symfony\Component\Messenger\Stamp\StampInterface;

final readonly class DeliveryStamp implements StampInterface
{
    public function __construct(public string $id)
    {
    }
}
