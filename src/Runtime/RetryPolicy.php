<?php

declare(strict_types=1);

namespace App\Runtime;

use App\Messages\CanBeGivenUp;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

final readonly class RetryPolicy implements RetryStrategyInterface
{
    public const int MAX_RETRIES = 3;
    private const int MAX_DOUBLINGS = 3;

    public function __construct(#[Autowire('%shop.retry_ms%')] private int $baseMs)
    {
    }

    public function isRetryable(Envelope $message, ?\Throwable $throwable = null): bool
    {
        return !$message->getMessage() instanceof CanBeGivenUp
            || RedeliveryStamp::getRetryCountFromEnvelope($message) < self::MAX_RETRIES;
    }

    public function getWaitingTime(Envelope $message, ?\Throwable $throwable = null): int
    {
        return $this->baseMs * 2 ** min(RedeliveryStamp::getRetryCountFromEnvelope($message), self::MAX_DOUBLINGS);
    }
}
