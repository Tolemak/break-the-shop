<?php

declare(strict_types=1);

namespace App\Payment;

use App\Runtime\DeliveryError;
use App\Runtime\StepRefused;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class Bank
{
    public function __construct(
        #[Autowire('%shop.bank_ms%')] private int $answerMs,
        #[Autowire('%shop.bank_timeout_ms%')] private int $timeoutMs,
    ) {
    }

    public function call(bool $hangs): void
    {
        usleep(1000 * ($hangs ? $this->timeoutMs : $this->answerMs));
        if ($hangs) {
            throw new StepRefused(DeliveryError::BankTimeout);
        }
    }
}
