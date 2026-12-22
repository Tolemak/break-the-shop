<?php

declare(strict_types=1);

namespace App\Payment;

use App\Runtime\Databases;
use App\Runtime\DeliveryError;
use App\Runtime\Service;
use App\Runtime\StepRefused;
use Doctrine\DBAL\Connection;

final readonly class Breaker
{
    private const int THRESHOLD = 3;
    private const int OPEN_MS = 4000;
    private const int TRIAL_MS = 2000;

    public function __construct(private Databases $databases)
    {
    }

    /** @param \Closure(): void $call */
    public function guard(string $shopId, bool $enabled, \Closure $call): void
    {
        $database = $this->database();
        $database->executeStatement('INSERT INTO breakers (shop_id) VALUES (?) ON CONFLICT DO NOTHING', [$shopId]);
        if ($enabled && !$this->allows($database, $shopId)) {
            $database->executeStatement('UPDATE breakers SET rejected = rejected + 1 WHERE shop_id = ?', [$shopId]);
            throw new StepRefused(DeliveryError::BreakerOpen);
        }
        $startedAt = self::now();
        try {
            $call();
        } catch (StepRefused $refusal) {
            $now = self::now();
            $database->executeStatement(
                'UPDATE breakers SET calls = calls + 1, failures = CASE WHEN CAST(? AS INTEGER) = 1 THEN failures + 1 ELSE 0 END, lost_ms = lost_ms + CAST(? AS INTEGER), trial_at = NULL,
                 opened_at = CASE WHEN CAST(? AS INTEGER) = 1 AND failures + 1 >= '.self::THRESHOLD.' THEN CAST(? AS INTEGER) END WHERE shop_id = ?',
                [(int) $enabled, $now - $startedAt, (int) $enabled, $now, $shopId],
            );
            throw $refusal;
        }
        $database->executeStatement('UPDATE breakers SET calls = calls + 1, failures = 0, opened_at = NULL, trial_at = NULL WHERE shop_id = ?', [$shopId]);
    }

    /** @return array{state: string, calls: int, rejected: int, lostMs: int} */
    public function read(string $shopId, bool $enabled): array
    {
        $row = $this->database()->fetchAssociative('SELECT opened_at, calls, rejected, lost_ms FROM breakers WHERE shop_id = ?', [$shopId]);
        $openedAt = false === $row ? null : $row['opened_at'];

        return [
            'state' => match (true) {
                !$enabled || null === $openedAt => 'closed',
                (int) $openedAt + self::OPEN_MS > self::now() => 'open',
                default => 'half_open',
            },
            'calls' => (int) ($row['calls'] ?? 0),
            'rejected' => (int) ($row['rejected'] ?? 0),
            'lostMs' => (int) ($row['lost_ms'] ?? 0),
        ];
    }

    private function allows(Connection $database, string $shopId): bool
    {
        $openedAt = $database->fetchOne('SELECT opened_at FROM breakers WHERE shop_id = ?', [$shopId]);
        if (null === $openedAt) {
            return true;
        }
        $now = self::now();

        return 1 === $database->executeStatement(
            'UPDATE breakers SET trial_at = ? WHERE shop_id = ? AND opened_at <= ? AND (trial_at IS NULL OR trial_at <= ?)',
            [$now, $shopId, $now - self::OPEN_MS, $now - self::TRIAL_MS],
        );
    }

    private function database(): Connection
    {
        return $this->databases->of(Service::Payment);
    }

    private static function now(): int
    {
        return (int) (microtime(true) * 1000);
    }
}
