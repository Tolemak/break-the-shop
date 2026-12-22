<?php

declare(strict_types=1);

namespace App\Runtime;

use App\Lab\Deliveries;
use App\Lab\EventKind;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

final class CurrentDelivery
{
    private ?string $id = null;
    public private(set) int $attempt = 1;

    public function __construct(private readonly Deliveries $deliveries)
    {
    }

    public function start(Envelope $envelope): void
    {
        $this->id = $envelope->last(DeliveryStamp::class)?->id;
        $this->attempt = RedeliveryStamp::getRetryCountFromEnvelope($envelope) + 1;
        if (null !== $this->id) {
            $this->deliveries->started($this->id, $this->attempt);
        }
    }

    public function finish(EventKind $outcome, ?DeliveryError $error = null): void
    {
        if (null !== $this->id) {
            $this->deliveries->finished($this->id, $this->attempt, $outcome, $error);
        }
    }

    public function retryAfter(int $delayMs): void
    {
        if (null !== $this->id) {
            $this->deliveries->retried($this->id, $this->attempt, $delayMs);
        }
    }
}
