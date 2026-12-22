<?php

declare(strict_types=1);

namespace App\Runtime;

enum DeliveryError: string
{
    case ServiceDown = 'service_down';
    case BankTimeout = 'bank_timeout';
    case BreakerOpen = 'breaker_open';
    case Unexpected = 'unexpected';
}
