<?php

declare(strict_types=1);

namespace App\Runtime;

use App\Messages\Message;
use Doctrine\DBAL\Connection;

final readonly class Parking
{
    public function __construct(
        private Databases $databases,
        private MessageRunner $runner,
        private Outbox $outbox,
    ) {
    }

    public function park(Service $service, Message $message, int $attempts, DeliveryError $error): bool
    {
        return 1 === $this->databases->of($service)->executeStatement(
            'INSERT INTO parked (message_id, shop_id, class, body, attempts, error, parked_at)
             SELECT ?, ?, ?, ?, ?, ?, ? WHERE NOT EXISTS (SELECT 1 FROM inbox WHERE message_id = ?)
             ON CONFLICT DO NOTHING',
            [
                $message->messageId, $message->shopId, $message::class, $message->encode(), $attempts,
                $error->value, new \DateTimeImmutable()->format(\DateTimeInterface::RFC3339_EXTENDED), $message->messageId,
            ],
        );
    }

    public function retry(string $shopId, string $messageId): bool
    {
        return $this->take($shopId, $messageId, function (Connection $database, Service $service, Message $message): Message {
            $this->outbox->store($service, [$message]);

            return $message;
        });
    }

    /** @throws BrokerUnreachable when the shop has no outbox and the failure could not be sent, the message stays parked */
    public function discard(string $shopId, string $messageId): bool
    {
        return $this->take($shopId, $messageId, $this->runner->giveUp(...));
    }

    /** @param \Closure(Connection, Service, Message): ?Message $decide returns the message to send */
    private function take(string $shopId, string $messageId, \Closure $decide): bool
    {
        $parked = $this->find($shopId, $messageId);
        if (null === $parked) {
            return false;
        }
        [$service, $message, $row] = $parked;
        [$taken, $next] = $this->databases->of($service)->transactional(static function (Connection $database) use ($service, $message, $decide): array {
            $taken = 1 === $database->delete('parked', ['message_id' => $message->messageId]);

            return [$taken, $taken ? $decide($database, $service, $message) : null];
        });
        if (null !== $next && !$this->outbox->publishOrLeave($service, [$next])) {
            $this->databases->of($service)->transactional(function (Connection $database) use ($message, $row): void {
                $this->runner->takeBack($database, $message);
                $database->insert('parked', $row);
            });
            throw new BrokerUnreachable();
        }

        return $taken;
    }

    /** @return list<array<string, mixed>> */
    public function ofShop(string $shopId): array
    {
        $parked = [];
        foreach (Service::cases() as $service) {
            foreach ($this->databases->of($service)->fetchAllAssociative('SELECT * FROM parked WHERE shop_id = ?', [$shopId]) as $row) {
                $message = Message::decode((string) $row['class'], (string) $row['body']);
                $parked[] = [
                    'messageId' => $message->messageId,
                    'service' => $service->value,
                    'message' => $message::name(),
                    'orderId' => $message->orderId,
                    'orderNumber' => $message->orderNumber,
                    'attempts' => (int) $row['attempts'],
                    'error' => $row['error'],
                    'parkedAt' => $row['parked_at'],
                ];
            }
        }
        usort($parked, static fn (array $a, array $b): int => $a['parkedAt'] <=> $b['parkedAt']);

        return $parked;
    }

    /** @return array{Service, Message, array<string, mixed>}|null */
    private function find(string $shopId, string $messageId): ?array
    {
        foreach (Service::cases() as $service) {
            $row = $this->databases->of($service)->fetchAssociative('SELECT * FROM parked WHERE shop_id = ? AND message_id = ?', [$shopId, $messageId]);
            if (false !== $row) {
                return [$service, Message::decode((string) $row['class'], (string) $row['body']), $row];
            }
        }

        return null;
    }
}
