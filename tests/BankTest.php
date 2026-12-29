<?php

declare(strict_types=1);

namespace App\Tests;

use App\Payment\Bank;
use App\Runtime\StepRefused;
use PHPUnit\Framework\TestCase;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class BankTest extends TestCase
{
    public function testADeadBankHoldsAWorkerOnlyAFewTimesForOneShop(): void
    {
        $bank = new Bank(0, 100, new RateLimiterFactory(['id' => 'bank_hang', 'policy' => 'sliding_window', 'limit' => 2, 'interval' => '1 minute'], new InMemoryStorage()));

        self::assertGreaterThanOrEqual(200, $first = self::hang($bank, 'one', 2));
        self::assertLessThan(100, self::hang($bank, 'one', 10), "waited $first ms before");
        self::assertGreaterThanOrEqual(100, self::hang($bank, 'two', 1));
    }

    private static function hang(Bank $bank, string $shop, int $calls): float
    {
        $started = hrtime(true);
        for ($call = 0; $call < $calls; ++$call) {
            try {
                $bank->call($shop, true);
                self::fail('A hanging bank answered');
            } catch (StepRefused) {
            }
        }

        return (hrtime(true) - $started) / 1e6;
    }
}
