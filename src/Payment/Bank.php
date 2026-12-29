<?php

declare(strict_types=1);

namespace App\Payment;

use App\Runtime\DeliveryError;
use App\Runtime\StepRefused;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

final readonly class Bank
{
    public function __construct(
        #[Autowire('%shop.bank_ms%')] private int $answerMs,
        #[Autowire('%shop.bank_timeout_ms%')] private int $timeoutMs,
        private RateLimiterFactoryInterface $bankHangLimiter,
    ) {
    }

    public function call(string $shopId, bool $hangs): void
    {
        if (!$hangs) {
            usleep(1000 * $this->answerMs);

            return;
        }
        // All shops share the workers, so one shop may hold them only so long. Then its calls fail at once.
        if ($this->bankHangLimiter->create($shopId)->consume()->isAccepted()) {
            usleep(1000 * $this->timeoutMs);
        }
        throw new StepRefused(DeliveryError::BankTimeout);
    }
}
