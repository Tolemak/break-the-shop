<?php

declare(strict_types=1);

namespace App\Runtime;

use App\Lab\EventKind;
use App\Lab\Shops;
use App\Lab\Timeline;
use App\Messages\Message;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;

final class WorkerListener
{
    private const float SWEEP_AGE = 3.0;

    private float $sweptAt = 0.0;
    private bool $working = false;

    public function __construct(
        private readonly MessageRunner $runner,
        private readonly Outbox $outbox,
        private readonly RetryPolicy $retry,
        private readonly Timeline $timeline,
        private readonly LoggerInterface $logger,
        private readonly CurrentDelivery $delivery,
        private readonly Parking $parking,
        private readonly Shops $shops,
        private readonly Heartbeats $heartbeats,
    ) {
    }

    #[AsEventListener]
    public function onStarted(WorkerStartedEvent $event): void
    {
        $this->working = true;
    }

    #[AsEventListener]
    public function onReceived(WorkerMessageReceivedEvent $event): void
    {
        $this->delivery->start($event->getEnvelope());
        $this->heartbeats->beat();
    }

    #[AsEventListener]
    public function onSending(SendMessageToTransportsEvent $event): void
    {
        if ($this->working) {
            $this->heartbeats->beat();
        }
    }

    #[AsEventListener(priority: -10)]
    public function onFailure(WorkerMessageFailedEvent $event): void
    {
        $this->heartbeats->beat();
        $message = $event->getEnvelope()->getMessage();
        $service = Service::ofTransport($event->getReceiverName());
        if (!$message instanceof Message || null === $service) {
            return;
        }
        $cause = $event->getThrowable();
        $cause = $cause instanceof HandlerFailedException ? $cause->getPrevious() : $cause;
        $error = $cause instanceof StepRefused ? $cause->error : DeliveryError::Unexpected;
        if (DeliveryError::Unexpected === $error) {
            $this->logger->error('Unexpected failure in {service}', ['service' => $service->value, 'exception' => $cause]);
        }
        $attempt = $this->delivery->attempt;
        $this->delivery->finish(EventKind::Failed, $error);
        $this->timeline->message(EventKind::Failed, $service, $message, attempt: $attempt);
        if ($event->willRetry()) {
            $delayMs = $this->retry->getWaitingTime($event->getEnvelope());
            $this->delivery->retryAfter($delayMs);
            $this->timeline->message(EventKind::RetryScheduled, $service, $message, attempt: $attempt, delayMs: $delayMs);

            return;
        }
        if (true === $this->shops->find($message->shopId)?->faults->parking) {
            if ($this->parking->park($service, $message, $attempt, $error)) {
                $this->timeline->message(EventKind::Parked, $service, $message, attempt: $attempt);
            }

            return;
        }
        if ($this->runner->abandon($service, $message)) {
            $this->timeline->message(EventKind::GaveUp, $service, $message, attempt: $attempt);
        }
    }

    #[AsEventListener]
    public function onRunning(WorkerRunningEvent $event): void
    {
        if (microtime(true) - $this->sweptAt < self::SWEEP_AGE) {
            return;
        }
        $this->sweptAt = microtime(true);
        foreach ($event->getWorker()->getMetadata()->getTransportNames() as $name) {
            $service = Service::tryFrom($name);
            if (null !== $service) {
                $this->outbox->sweep($service, self::SWEEP_AGE);
            }
        }
        $this->heartbeats->beat();
    }
}
