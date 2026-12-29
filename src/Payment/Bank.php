<?php

declare(strict_types=1);

namespace App\Payment;

use App\Runtime\Databases;
use App\Runtime\DeliveryError;
use App\Runtime\Service;
use App\Runtime\StepRefused;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class Bank
{
    private const int MAX_WAITS = 20;
    private const int WINDOW_MS = 600_000;

    /** @param (\Closure(int): void)|null $sleep takes microseconds, usleep by default */
    public function __construct(
        #[Autowire('%shop.bank_ms%')] private int $answerMs,
        #[Autowire('%shop.bank_timeout_ms%')] private int $timeoutMs,
        private Databases $databases,
        private ?\Closure $sleep = null,
    ) {
    }

    public function call(string $shopId, bool $hangs): void
    {
        $sleep = $this->sleep ?? usleep(...);
        if (!$hangs) {
            $sleep(1000 * $this->answerMs);

            return;
        }
        // All shops share the workers, so one shop may hold them only so long. Then its calls fail at once.
        if ($this->mayWait($shopId)) {
            $sleep(1000 * $this->timeoutMs);
        }
        throw new StepRefused(DeliveryError::BankTimeout);
    }

    /** One statement counts and adds, so workers in different containers cannot pass the limit together */
    private function mayWait(string $shopId): bool
    {
        $now = (int) (microtime(true) * 1000);

        return 1 === $this->databases->of(Service::Payment)->executeStatement(
            'INSERT INTO bank_waits (shop_id, started_at)
             SELECT ?, ? WHERE (SELECT COUNT(*) FROM bank_waits WHERE shop_id = ? AND started_at > ?) < '.self::MAX_WAITS,
            [$shopId, $now, $shopId, $now - self::WINDOW_MS],
        );
    }
}
