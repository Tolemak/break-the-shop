<?php

declare(strict_types=1);

namespace App\Runtime;

use App\Lab\EventKind;
use App\Lab\Shop;
use App\Lab\Shops;
use App\Lab\Timeline;
use App\Messages\Message;
use App\Messages\PaymentCharged;
use App\Messages\StepFailed;
use Doctrine\DBAL\Connection;

final readonly class MessageRunner
{
    private const string DONE = 'done';
    private const string ABANDONED = 'abandoned';

    public function __construct(
        private Databases $databases,
        private Outbox $outbox,
        private Shops $shops,
        private Timeline $timeline,
        private CurrentDelivery $delivery,
    ) {
    }

    /**
     * @template T
     *
     * @param \Closure(Connection, T|null): Outcome $effect
     * @param (\Closure(Shop): T)|null              $prepare
     */
    public function run(Service $service, Message $message, \Closure $effect, ?\Closure $prepare = null): void
    {
        $shop = $this->shops->find($message->shopId);
        if (null === $shop) {
            return;
        }
        $faults = $shop->faults;
        $this->timeline->message(EventKind::Delivered, $service, $message);
        if ($faults->isDown($service)) {
            throw new StepRefused(DeliveryError::ServiceDown);
        }

        $database = $this->databases->of($service);
        $known = $this->state($database, $message);
        $skip = null !== $known && ($faults->deduplication || self::ABANDONED === $known);
        $prepared = $skip || null === $prepare ? null : $prepare($shop);
        [$kind, $messages] = $database->transactional(function (Connection $database) use ($service, $message, $effect, $faults, $prepared): array {
            $repeated = !$this->claim($database, $message, self::DONE);
            if ($repeated && ($faults->deduplication || self::ABANDONED === $this->state($database, $message))) {
                return [EventKind::DuplicateIgnored, []];
            }
            $database->delete('parked', ['message_id' => $message->messageId]);
            $outcome = $effect($database, $prepared);
            if ($faults->outbox) {
                $this->outbox->store($service, $outcome->messages);
            }
            $kind = match (true) {
                !$repeated => EventKind::Handled,
                $outcome->changed => EventKind::DuplicateApplied,
                default => EventKind::DuplicateIgnored,
            };

            return [$kind, $outcome->messages];
        });
        $this->delivery->finish($kind);
        $this->timeline->message($kind, $service, $message);
        if ($faults->crash && array_any($messages, static fn (Message $reply): bool => $reply instanceof PaymentCharged)) {
            $this->timeline->message(EventKind::WorkerDied, $service, $message);

            return;
        }
        $this->outbox->publish($service, $messages);
    }

    public function abandon(Service $service, Message $message): bool
    {
        $failure = $this->databases->of($service)->transactional(fn (Connection $database): ?StepFailed => $this->giveUp($database, $service, $message));
        if (null !== $failure) {
            $this->outbox->publish($service, [$failure]);
        }

        return null !== $failure;
    }

    public function giveUp(Connection $database, Service $service, Message $message): ?StepFailed
    {
        if (!$this->claim($database, $message, self::ABANDONED)) {
            return null;
        }
        $failure = StepFailed::after($message);
        if ($this->shops->find($message->shopId)->faults->outbox ?? true) {
            $this->outbox->store($service, [$failure]);
        }

        return $failure;
    }

    public function takeBack(Connection $database, Message $message): void
    {
        $database->delete('inbox', ['message_id' => $message->messageId, 'state' => self::ABANDONED]);
    }

    private function claim(Connection $database, Message $message, string $state): bool
    {
        return 1 === $database->executeStatement(
            'INSERT INTO inbox (message_id, shop_id, state) VALUES (?, ?, ?) ON CONFLICT DO NOTHING',
            [$message->messageId, $message->shopId, $state],
        );
    }

    private function state(Connection $database, Message $message): ?string
    {
        $state = $database->fetchOne('SELECT state FROM inbox WHERE message_id = ?', [$message->messageId]);

        return false === $state ? null : (string) $state;
    }
}
