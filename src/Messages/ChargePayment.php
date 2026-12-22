<?php

declare(strict_types=1);

namespace App\Messages;

use App\Runtime\Service;

final readonly class ChargePayment extends Message implements CanBeGivenUp
{
    public static function recipient(): Service
    {
        return Service::Payment;
    }
}
