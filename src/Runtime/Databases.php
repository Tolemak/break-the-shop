<?php

declare(strict_types=1);

namespace App\Runtime;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class Databases
{
    private const array MESSAGING = [
        'CREATE TABLE IF NOT EXISTS inbox (message_id TEXT PRIMARY KEY, shop_id TEXT NOT NULL, state TEXT NOT NULL)',
        'CREATE INDEX IF NOT EXISTS inbox_shop ON inbox (shop_id)',
        'CREATE TABLE IF NOT EXISTS outbox (message_id TEXT PRIMARY KEY, shop_id TEXT NOT NULL, class TEXT NOT NULL, body TEXT NOT NULL, created_at REAL NOT NULL)',
        'CREATE INDEX IF NOT EXISTS outbox_created ON outbox (created_at)',
        'CREATE TABLE IF NOT EXISTS parked (message_id TEXT PRIMARY KEY, shop_id TEXT NOT NULL, class TEXT NOT NULL, body TEXT NOT NULL, attempts INTEGER NOT NULL, error TEXT NOT NULL, parked_at TEXT NOT NULL)',
        'CREATE INDEX IF NOT EXISTS parked_shop ON parked (shop_id)',
    ];

    private const array TABLES = [
        'ordering' => [
            'CREATE TABLE IF NOT EXISTS orders (id TEXT PRIMARY KEY, shop_id TEXT NOT NULL, number INTEGER NOT NULL, quantity INTEGER NOT NULL, total_cents INTEGER NOT NULL, status TEXT NOT NULL, reason TEXT, burst_id TEXT, created_at TEXT NOT NULL, finished_at INTEGER, UNIQUE (shop_id, number))',
            'CREATE TABLE IF NOT EXISTS saga_steps (id INTEGER PRIMARY KEY, shop_id TEXT NOT NULL, order_id TEXT NOT NULL, at INTEGER NOT NULL, trigger_name TEXT NOT NULL, from_status TEXT, to_status TEXT NOT NULL, commands TEXT NOT NULL)',
            'CREATE INDEX IF NOT EXISTS saga_steps_shop ON saga_steps (shop_id, order_id)',
            'CREATE TABLE IF NOT EXISTS bursts (id TEXT PRIMARY KEY, shop_id TEXT NOT NULL, size INTEGER NOT NULL, accepted INTEGER NOT NULL, consumers INTEGER NOT NULL, breaker INTEGER NOT NULL, started_at INTEGER NOT NULL)',
            'CREATE INDEX IF NOT EXISTS bursts_shop ON bursts (shop_id, started_at)',
        ],
        'inventory' => [
            'CREATE TABLE IF NOT EXISTS reservations (id INTEGER PRIMARY KEY, shop_id TEXT NOT NULL, order_id TEXT NOT NULL, quantity INTEGER NOT NULL)',
            'CREATE INDEX IF NOT EXISTS reservations_shop ON reservations (shop_id, order_id)',
            'CREATE TABLE IF NOT EXISTS stock_reads (id INTEGER PRIMARY KEY, shop_id TEXT NOT NULL, order_id TEXT NOT NULL, read_at INTEGER NOT NULL)',
            'CREATE INDEX IF NOT EXISTS stock_reads_shop ON stock_reads (shop_id, read_at)',
        ],
        'payment' => [
            'CREATE TABLE IF NOT EXISTS entries (id INTEGER PRIMARY KEY, shop_id TEXT NOT NULL, order_id TEXT NOT NULL, amount_cents INTEGER NOT NULL)',
            'CREATE INDEX IF NOT EXISTS entries_shop ON entries (shop_id, order_id)',
            'CREATE TABLE IF NOT EXISTS breakers (shop_id TEXT PRIMARY KEY, failures INTEGER NOT NULL DEFAULT 0, opened_at INTEGER, trial_at INTEGER, calls INTEGER NOT NULL DEFAULT 0, rejected INTEGER NOT NULL DEFAULT 0, lost_ms INTEGER NOT NULL DEFAULT 0)',
            'CREATE TABLE IF NOT EXISTS bank_waits (id INTEGER PRIMARY KEY, shop_id TEXT NOT NULL, started_at INTEGER NOT NULL)',
            'CREATE INDEX IF NOT EXISTS bank_waits_shop ON bank_waits (shop_id, started_at)',
        ],
        'shipping' => [
            'CREATE TABLE IF NOT EXISTS shipments (id INTEGER PRIMARY KEY, shop_id TEXT NOT NULL, order_id TEXT NOT NULL)',
            'CREATE INDEX IF NOT EXISTS shipments_shop ON shipments (shop_id, order_id)',
        ],
        'lab' => [
            'CREATE TABLE IF NOT EXISTS shops (id TEXT PRIMARY KEY, faults TEXT NOT NULL, stock INTEGER NOT NULL, created_at INTEGER NOT NULL)',
            'CREATE TABLE IF NOT EXISTS timeline (seq INTEGER PRIMARY KEY AUTOINCREMENT, shop_id TEXT NOT NULL, entry TEXT NOT NULL)',
            'CREATE INDEX IF NOT EXISTS timeline_shop ON timeline (shop_id, seq)',
            'CREATE TABLE IF NOT EXISTS deliveries (id TEXT NOT NULL, attempt INTEGER NOT NULL, shop_id TEXT NOT NULL, order_id TEXT NOT NULL, message_id TEXT NOT NULL, causation_id TEXT, service TEXT NOT NULL, message TEXT NOT NULL, consumer TEXT, queued_at INTEGER NOT NULL, available_at INTEGER NOT NULL, started_at INTEGER, finished_at INTEGER, outcome TEXT, error TEXT, PRIMARY KEY (id, attempt))',
            'CREATE INDEX IF NOT EXISTS deliveries_shop ON deliveries (shop_id, order_id)',
        ],
    ];

    /** @var array<string, Connection> */
    private array $open = [];

    public function __construct(#[Autowire('%shop.data_dir%')] private readonly string $directory)
    {
    }

    public function of(Service $service): Connection
    {
        return $this->open($service->value);
    }

    public function lab(): Connection
    {
        return $this->open('lab');
    }

    public function forget(string $shopId): void
    {
        foreach (Service::cases() as $service) {
            $database = $this->of($service);
            $tables = match ($service) {
                Service::Ordering => ['orders', 'saga_steps', 'bursts'],
                Service::Inventory => ['reservations', 'stock_reads'],
                Service::Payment => ['entries', 'breakers', 'bank_waits'],
                Service::Shipping => ['shipments'],
            };
            foreach ([...$tables, 'inbox', 'outbox', 'parked'] as $name) {
                $database->executeStatement(\sprintf('DELETE FROM %s WHERE shop_id = ?', $name), [$shopId]);
            }
        }
        $this->lab()->executeStatement('DELETE FROM timeline WHERE shop_id = ?', [$shopId]);
        $this->lab()->executeStatement('DELETE FROM deliveries WHERE shop_id = ?', [$shopId]);
        $this->lab()->executeStatement('DELETE FROM shops WHERE id = ?', [$shopId]);
    }

    private function open(string $name): Connection
    {
        if (isset($this->open[$name])) {
            return $this->open[$name];
        }
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o770, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Cannot create the data directory');
        }
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->directory.'/'.$name.'.sqlite']);
        $connection->executeStatement('PRAGMA busy_timeout = 5000');
        $this->enableWal($connection, $name);
        $connection->executeStatement('PRAGMA synchronous = NORMAL');
        foreach ([...self::TABLES[$name], ...('lab' === $name ? [] : self::MESSAGING)] as $statement) {
            $connection->executeStatement($statement);
        }

        return $this->open[$name] = $connection;
    }

    /** SQLite ignores busy_timeout while it switches a new file to WAL */
    private function enableWal(Connection $connection, string $name): void
    {
        $lock = fopen($this->directory.'/'.$name.'.lock', 'c');
        if (false === $lock || !flock($lock, \LOCK_EX)) {
            throw new \RuntimeException('Cannot lock the data directory');
        }
        $connection->executeStatement('PRAGMA journal_mode = WAL');
        fclose($lock);
    }
}
