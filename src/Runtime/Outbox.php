<?php

declare(strict_types=1);

namespace App\Runtime;

use App\Lab\Deliveries;
use App\Lab\EventKind;
use App\Lab\Shops;
use App\Lab\Timeline;
use App\Messages\Message;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Exception\ExceptionInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Uid\Uuid;

final readonly class Outbox
{
    public function __construct(
        private Databases $databases,
        private MessageBusInterface $bus,
        private Shops $shops,
        private Timeline $timeline,
        private Deliveries $deliveries,
        private LoggerInterface $logger,
        #[Autowire('%shop.slow_ms%')] private int $slowMs,
    ) {
    }

    /** @param list<Message> $messages */
    public function store(Service $sender, array $messages): void
    {
        foreach ($messages as $message) {
            $this->databases->of($sender)->insert('outbox', [
                'message_id' => $message->messageId,
                'shop_id' => $message->shopId,
                'class' => $message::class,
                'body' => $message->encode(),
                'created_at' => microtime(true),
            ]);
        }
    }

    /** @param list<Message> $messages */
    public function publish(Service $sender, array $messages): void
    {
        foreach ($messages as $message) {
            $this->send($sender, $message);
            $this->databases->of($sender)->delete('outbox', ['message_id' => $message->messageId]);
        }
    }

    /**
     * @param list<Message> $messages
     *
     * @return bool false when a message was neither sent nor stored, so nobody will send it later
     */
    public function publishOrLeave(Service $sender, array $messages): bool
    {
        try {
            $this->publish($sender, $messages);

            return true;
        } catch (ExceptionInterface $exception) {
            $this->logger->error('Broker unreachable, the worker will send the stored messages later', ['exception' => $exception]);
        }

        return array_all($messages, fn (Message $message): bool => $this->holds($sender, $message));
    }

    private function holds(Service $sender, Message $message): bool
    {
        return false !== $this->databases->of($sender)->fetchOne('SELECT 1 FROM outbox WHERE message_id = ?', [$message->messageId]);
    }

    public function sweep(Service $sender, float $olderThanSeconds): int
    {
        $rows = $this->databases->of($sender)->fetchAllAssociative(
            'SELECT class, body FROM outbox WHERE created_at <= ? ORDER BY created_at LIMIT 50',
            [microtime(true) - $olderThanSeconds],
        );
        $messages = [];
        foreach ($rows as $row) {
            $messages[] = Message::decode((string) $row['class'], (string) $row['body']);
        }
        $this->publish($sender, $messages);

        return \count($messages);
    }

    private function send(Service $sender, Message $message): void
    {
        $faults = $this->shops->find($message->shopId)?->faults;
        if (null === $faults) {
            return;
        }
        $delayMs = $faults->slow ? $this->slowMs : 0;
        $stamps = [new TransportNamesStamp([$message::recipient()->transport($faults->consumers)])];
        if ($faults->slow) {
            $stamps[] = new DelayStamp($delayMs);
        }
        for ($copy = 0; $copy < ($faults->duplicates ? 2 : 1); ++$copy) {
            $this->timeline->message(EventKind::Published, $sender, $message, target: $message::recipient(), delayMs: $faults->slow ? $this->slowMs : null);
            $id = Uuid::v7()->toRfc4122();
            $this->deliveries->sent($id, $message, $delayMs);
            try {
                $this->bus->dispatch($message, [...$stamps, new DeliveryStamp($id)]);
            } catch (ExceptionInterface $exception) {
                $this->deliveries->notSent($id);
                throw $exception;
            }
        }
    }
}
