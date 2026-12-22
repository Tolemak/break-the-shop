<?php

declare(strict_types=1);

namespace App\Lab;

use App\Messages\Message;
use App\Runtime\Databases;
use App\Runtime\DeliveryError;
use App\Runtime\Service;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class Deliveries
{
    private const int WINDOW_MS = 60_000;

    public function __construct(private Databases $databases, #[Autowire('%env(WORKER_NAME)%')] private string $consumer)
    {
    }

    public function sent(string $id, Message $message, int $delayMs): void
    {
        $now = self::now();
        $this->databases->lab()->insert('deliveries', [
            'id' => $id,
            'attempt' => 1,
            'shop_id' => $message->shopId,
            'order_id' => $message->orderId,
            'message_id' => $message->messageId,
            'causation_id' => $message->causationId,
            'service' => $message::recipient()->value,
            'message' => $message::name(),
            'queued_at' => $now,
            'available_at' => $now + $delayMs,
        ]);
    }

    public function notSent(string $id): void
    {
        $this->databases->lab()->delete('deliveries', ['id' => $id]);
    }

    public function started(string $id, int $attempt): void
    {
        $this->databases->lab()->update('deliveries', ['started_at' => self::now(), 'consumer' => $this->consumer], ['id' => $id, 'attempt' => $attempt]);
    }

    public function finished(string $id, int $attempt, EventKind $outcome, ?DeliveryError $error = null): void
    {
        $this->databases->lab()->update(
            'deliveries',
            ['finished_at' => self::now(), 'outcome' => $outcome->value, 'error' => $error?->value],
            ['id' => $id, 'attempt' => $attempt],
        );
    }

    public function retried(string $id, int $failedAttempt, int $delayMs): void
    {
        $now = self::now();
        $this->databases->lab()->executeStatement(
            'INSERT INTO deliveries (id, attempt, shop_id, order_id, message_id, causation_id, service, message, queued_at, available_at)
             SELECT id, attempt + 1, shop_id, order_id, message_id, causation_id, service, message, ?, ? FROM deliveries WHERE id = ? AND attempt = ?
             ON CONFLICT DO NOTHING',
            [$now, $now + $delayMs, $id, $failedAttempt],
        );
    }

    /** @return list<array<string, mixed>> */
    public function ofOrder(string $shopId, string $orderId): array
    {
        $rows = $this->databases->lab()->fetchAllAssociative(
            'SELECT * FROM deliveries WHERE shop_id = ? AND order_id = ? ORDER BY queued_at, rowid',
            [$shopId, $orderId],
        );

        return array_map(static fn (array $row): array => [
            'id' => $row['id'].'-'.$row['attempt'],
            'messageId' => $row['message_id'],
            'causationId' => $row['causation_id'],
            'service' => $row['service'],
            'message' => $row['message'],
            'attempt' => (int) $row['attempt'],
            'consumer' => $row['consumer'],
            'queuedAt' => (int) $row['queued_at'],
            'availableAt' => (int) $row['available_at'],
            'startedAt' => self::integer($row['started_at']),
            'finishedAt' => self::integer($row['finished_at']),
            'outcome' => $row['outcome'],
            'error' => $row['error'],
        ], $rows);
    }

    /** @return array<string, array{queued: int, delayed: int, running: int, finished: int, failed: int, waitP50Ms: int|null, waitP95Ms: int|null}> */
    public function metrics(string $shopId): array
    {
        $now = self::now();
        $rows = $this->databases->lab()->fetchAllAssociative(
            'SELECT service, available_at, started_at, finished_at, outcome FROM deliveries WHERE shop_id = ? AND (finished_at IS NULL OR finished_at > ?)',
            [$shopId, $now - self::WINDOW_MS],
        );
        $metrics = [];
        foreach (Service::cases() as $service) {
            $count = ['queued' => 0, 'delayed' => 0, 'running' => 0, 'finished' => 0, 'failed' => 0];
            $waits = [];
            foreach ($rows as $row) {
                if ($row['service'] !== $service->value) {
                    continue;
                }
                ++$count[match (true) {
                    EventKind::Failed->value === $row['outcome'] => 'failed',
                    null !== $row['finished_at'] => 'finished',
                    null !== $row['started_at'] => 'running',
                    (int) $row['available_at'] > $now => 'delayed',
                    default => 'queued',
                }];
                if (null !== $row['started_at']) {
                    $waits[] = max(0, (int) $row['started_at'] - (int) $row['available_at']);
                }
            }
            sort($waits);
            $metrics[$service->value] = [...$count, 'waitP50Ms' => self::percentile($waits, 0.5), 'waitP95Ms' => self::percentile($waits, 0.95)];
        }

        return $metrics;
    }

    /** @param list<int> $sorted */
    private static function percentile(array $sorted, float $share): ?int
    {
        return [] === $sorted ? null : $sorted[(int) ceil(\count($sorted) * $share) - 1];
    }

    private static function integer(mixed $value): ?int
    {
        return null === $value ? null : (int) $value;
    }

    private static function now(): int
    {
        return (int) (microtime(true) * 1000);
    }
}
