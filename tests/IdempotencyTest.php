<?php

declare(strict_types=1);

namespace App\Tests;

use App\Kernel;
use App\Lab\Shops;
use App\Ordering\Orders;
use App\Runtime\Outbox;
use App\Runtime\Service;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Request;

final class IdempotencyTest extends ShopTestCase
{
    private const string KEY = 'first-order-of-a-visitor';

    public function testARepeatedRequestReturnsTheFirstOrder(): void
    {
        $shop = $this->openShop();
        $first = $this->order($shop, self::KEY);
        $this->work();
        self::assertSame($first, $this->order($shop, self::KEY));
        self::assertSame($first, $this->order($shop, self::KEY));
        $this->work();

        $snapshot = $this->api('GET', "/$shop");
        self::assertSame([$first['orderId']], array_column($snapshot['orders'], 'id'));
        self::assertSame(4900, $snapshot['ledger']['chargedCents']);
    }

    public function testOrdersWithoutAKeyOrWithAnotherKeyAreSeparate(): void
    {
        $shop = $this->openShop();
        $ids = [];
        foreach ([null, null, self::KEY, strrev(self::KEY)] as $key) {
            $ids[] = $this->order($shop, $key)['orderId'];
        }

        self::assertCount(4, array_unique($ids));
    }

    public function testTheSameKeyWithAnotherBodyIsRefused(): void
    {
        $shop = $this->openShop();
        $this->order($shop, self::KEY);

        self::assertSame(['error' => 'idempotency_key_reused'], $this->order($shop, self::KEY, 2, 422));
        self::assertCount(1, $this->service(Orders::class)->ofShop($shop));
    }

    #[TestWith([''])]
    #[TestWith(['0123456789abcde'])]
    #[TestWith(['01234567890123456789012345678901234567890123456789012345678901234'])]
    #[TestWith(['0123456789 abcdef'])]
    #[TestWith(["0123456789abcdef\n"])]
    #[TestWith(['0123456789abcdef, 0123456789abcdef'])]
    public function testRefusesABadKey(string $key): void
    {
        $shop = $this->openShop();

        self::assertSame(['error' => 'invalid_idempotency_key'], $this->order($shop, $key, status: 422));
        self::assertSame([], $this->service(Orders::class)->ofShop($shop));
    }

    #[TestWith(['0123456789abcdef'])]
    #[TestWith(['0123456789012345678901234567890123456789012345678901234567890-_Z'])]
    public function testAcceptsTheShortestAndTheLongestKey(string $key): void
    {
        $shop = $this->openShop();

        self::assertSame($this->order($shop, $key), $this->order($shop, $key));
    }

    public function testTheSameKeyInAnotherShopIsAnotherOrder(): void
    {
        $one = $this->order($this->openShop(), self::KEY);
        $two = $this->order($this->openShop(), self::KEY);

        self::assertNotSame($one, $two);
    }

    public function testAKeyDisappearsWithItsShop(): void
    {
        $shop = $this->openShop();
        $this->order($shop, self::KEY);
        $this->databases()->lab()->executeStatement('UPDATE shops SET created_at = 0');

        self::assertSame(['error' => 'shop_not_found'], $this->order($shop, self::KEY, status: 404));
        $this->service(Shops::class)->removeExpired();
        self::assertSame(0, $this->storedKeys());
    }

    public function testAnOrderTurnedAwayDoesNotUseUpItsKey(): void
    {
        $shop = $this->openShop();
        $this->breakShop($shop, admission: true);
        $this->api('POST', "/$shop/bursts", ['size' => 5, 'quantity' => 1], 202);
        self::assertSame(['error' => 'shop_busy'], $this->order($shop, self::KEY, status: 429));
        self::assertSame(0, $this->storedKeys());
        $this->databases()->of(Service::Ordering)->executeStatement("UPDATE orders SET status = 'cancelled', finished_at = 1");

        $accepted = $this->order($shop, self::KEY);
        $this->api('POST', "/$shop/bursts", ['size' => 4, 'quantity' => 1], 202);
        $this->order($shop, null, status: 429);
        self::assertSame($accepted, $this->order($shop, self::KEY));
    }

    public function testAFullShopStillAnswersAKnownKey(): void
    {
        $shop = $this->openShop();
        $first = $this->order($shop, self::KEY);
        $found = $this->service(Shops::class)->find($shop);
        self::assertNotNull($found);
        self::assertCount(Orders::LIMIT - 1, $this->service(Orders::class)->place($found, 1, Orders::LIMIT - 1));

        self::assertSame(['error' => 'order_limit'], $this->order($shop, strrev(self::KEY), status: 429));
        self::assertSame($first, $this->order($shop, self::KEY));
        self::assertSame([Orders::LIMIT, 1, 0], $this->stored());
    }

    public function testADatabaseFromBeforeTheKeysAcceptsThem(): void
    {
        $shop = $this->openShop();
        $old = $this->order($shop, null);
        $this->databases()->of(Service::Ordering)->executeStatement('DROP TABLE order_keys');
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();

        $first = $this->order($shop, self::KEY);
        self::assertSame($first, $this->order($shop, self::KEY));
        self::assertNotSame($old, $first);
        self::assertSame([2, 1, 0], $this->stored());
    }

    public function testACrashBeforePublishingLeavesOneOrderAndItsMessage(): void
    {
        $shop = $this->openShop();
        $lab = $this->databases()->lab();
        $lab->executeStatement("CREATE TRIGGER crash BEFORE INSERT ON timeline BEGIN SELECT RAISE(ABORT, 'crash'); END");
        try {
            $this->send($shop, self::KEY, 1, 500);
        } finally {
            $lab->executeStatement('DROP TRIGGER crash');
        }
        self::assertSame([1, 1, 1], $this->stored());

        $id = $this->service(Orders::class)->ofShop($shop)[0]['order']->id;
        self::assertSame(['orderId' => $id], $this->order($shop, self::KEY));
        self::assertSame([1, 1, 1], $this->stored());

        self::assertSame(1, $this->service(Outbox::class)->sweep(Service::Ordering, 0));
        self::assertSame([1, 1, 0], $this->stored());
        $this->work();
        $snapshot = $this->api('GET', "/$shop");
        self::assertSame([[$id, 'completed']], array_map(static fn (array $order): array => [$order['id'], $order['status']], $snapshot['orders']));
        self::assertSame(4900, $snapshot['ledger']['chargedCents']);
    }

    public function testAnOrderWaitsForAShortLock(): void
    {
        $shop = $this->openShop();
        self::assertSame([0, 0, 0], $this->stored());
        $code = '$database = new PDO($argv[1]); $database->exec("BEGIN IMMEDIATE"); echo "locked\n"; usleep(300000); $database->exec("COMMIT");';
        $process = proc_open([\PHP_BINARY, '-r', $code, $this->orderingDsn()], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        self::assertSame("locked\n", fgets($pipes[1]));

        $first = $this->order($shop, self::KEY);
        self::assertSame(0, proc_close($process));
        self::assertSame($first, $this->order($shop, self::KEY));
        self::assertSame([1, 1, 0], $this->stored());
    }

    public function testALockHeldTooLongLeavesTheKeyUnused(): void
    {
        $shop = $this->openShop();
        $this->databases()->of(Service::Ordering)->executeStatement('PRAGMA busy_timeout = 0');
        $other = new \PDO($this->orderingDsn());
        $other->exec('BEGIN IMMEDIATE');
        $this->send($shop, self::KEY, 1, 500);
        $other->exec('ROLLBACK');
        self::assertSame([0, 0, 0], $this->stored());

        $first = $this->order($shop, self::KEY);
        self::assertSame($first, $this->order($shop, self::KEY));
        self::assertSame([1, 1, 0], $this->stored());
    }

    public function testParallelRequestsWithOneKeyCreateOneOrder(): void
    {
        $shop = $this->openShop();
        $code = \sprintf(
            'require %s; $kernel = new \%s("test", %s); $kernel->boot(); echo "ready\n"; fgets(STDIN);
            $response = $kernel->handle(\%s::create("/api/shops/%s/orders", "POST", server: ["HTTP_IDEMPOTENCY_KEY" => "%s"], content: "{\"quantity\":1}"));
            echo $response->getStatusCode(), " ", $response->getContent();',
            var_export(__DIR__.'/bootstrap.php', true),
            Kernel::class,
            var_export(self::$kernel?->isDebug(), true),
            Request::class,
            $shop,
            self::KEY,
        );
        $processes = [];
        for ($i = 0; $i < 6; ++$i) {
            $process = proc_open([\PHP_BINARY, '-r', $code], [['pipe', 'r'], ['pipe', 'w']], $pipes, env_vars: ['APP_ENV' => 'test'] + getenv());
            self::assertIsResource($process);
            $processes[] = [$process, $pipes];
        }
        $ready = array_map(static fn (array $entry): string|false => fgets($entry[1][1]), $processes);
        foreach ($processes as [, $pipes]) {
            fclose($pipes[0]);
        }
        $answers = [];
        foreach ($processes as [$process, $pipes]) {
            $answers[] = stream_get_contents($pipes[1]);
            proc_close($process);
        }

        self::assertSame(array_fill(0, 6, "ready\n"), $ready);
        $orders = $this->service(Orders::class)->ofShop($shop);
        self::assertCount(1, $orders);
        self::assertSame(array_fill(0, 6, '202 {"orderId":"'.$orders[0]['order']->id.'"}'), $answers);
    }

    /** @return array<string, string> */
    private function order(string $shop, ?string $key, int $quantity = 1, int $status = 202): array
    {
        return json_decode($this->send($shop, $key, $quantity, $status), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function send(string $shop, ?string $key, int $quantity, int $status): string
    {
        $this->client->request(
            'POST',
            "/api/shops/$shop/orders",
            server: null === $key ? [] : ['HTTP_IDEMPOTENCY_KEY' => $key],
            content: json_encode(['quantity' => $quantity], \JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame($status);

        return (string) $this->client->getResponse()->getContent();
    }

    private function orderingDsn(): string
    {
        $directory = static::getContainer()->getParameter('shop.data_dir');
        self::assertIsString($directory);

        return 'sqlite:'.$directory.'/ordering.sqlite';
    }

    private function storedKeys(): int
    {
        return $this->stored()[1];
    }

    /** @return array{int, int, int} the number of orders, keys and outbox rows */
    private function stored(): array
    {
        $database = $this->databases()->of(Service::Ordering);

        return [
            (int) $database->fetchOne('SELECT COUNT(*) FROM orders'),
            (int) $database->fetchOne('SELECT COUNT(*) FROM order_keys'),
            (int) $database->fetchOne('SELECT COUNT(*) FROM outbox'),
        ];
    }
}
