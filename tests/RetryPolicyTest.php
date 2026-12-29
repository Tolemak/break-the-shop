<?php

declare(strict_types=1);

namespace App\Tests;

use App\Messages\RefundPayment;
use App\Runtime\RetryPolicy;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

final class RetryPolicyTest extends TestCase
{
    #[TestWith([0, 1000])]
    #[TestWith([1, 2000])]
    #[TestWith([2, 4000])]
    #[TestWith([3, 8000])]
    #[TestWith([6, 64000])]
    #[TestWith([500, 64000])]
    public function testWaitsLongerAfterEveryFailureUpToACap(int $failures, int $waitMs): void
    {
        $envelope = new Envelope(RefundPayment::about('shop', 'order', 1, 1, 4900), [new RedeliveryStamp($failures)]);
        $policy = new RetryPolicy(1000);

        self::assertSame($waitMs, $policy->getWaitingTime($envelope));
        self::assertTrue($policy->isRetryable($envelope));
    }
}
