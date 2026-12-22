<?php

declare(strict_types=1);

namespace App\Ordering;

use App\Lab\Timeline;
use App\Messages\Message;
use App\Messages\PaymentCharged;
use App\Messages\PaymentRefunded;
use App\Messages\ShipmentCreated;
use App\Messages\StepFailed;
use App\Messages\StockRejected;
use App\Messages\StockReleased;
use App\Messages\StockReserved;
use App\Runtime\MessageRunner;
use App\Runtime\Outcome;
use App\Runtime\Service;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(handles: StockReserved::class)]
#[AsMessageHandler(handles: StockRejected::class)]
#[AsMessageHandler(handles: StockReleased::class)]
#[AsMessageHandler(handles: PaymentCharged::class)]
#[AsMessageHandler(handles: PaymentRefunded::class)]
#[AsMessageHandler(handles: ShipmentCreated::class)]
#[AsMessageHandler(handles: StepFailed::class)]
final readonly class OrderingHandler
{
    public function __construct(private MessageRunner $runner, private Orders $orders, private Timeline $timeline, private SagaJournal $journal)
    {
    }

    public function __invoke(Message $reply): void
    {
        $changed = null;
        $this->runner->run(Service::Ordering, $reply, function (Connection $database) use ($reply, &$changed): Outcome {
            $order = $this->orders->find($database, $reply->orderId);
            $before = $order?->status;
            $commands = $order?->on($reply);
            if (null === $order || null === $commands) {
                return Outcome::unchanged();
            }
            $this->orders->save($database, $order);
            $this->journal->add($database, $order, $before, $reply::name(), $commands);
            $changed = $before === $order->status ? null : $order;

            return Outcome::changed(...$commands);
        });
        if ($changed instanceof Order) {
            $this->timeline->status($changed->shopId, $changed->id, $changed->number, $changed->status);
        }
    }
}
