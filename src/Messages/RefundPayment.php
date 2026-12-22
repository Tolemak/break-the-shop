<?php

declare(strict_types=1);

namespace App\Messages;

use App\Runtime\Service;

final readonly class RefundPayment extends Message
{
    public static function recipient(): Service
    {
        return Service::Payment;
    }
}
