<?php

declare(strict_types=1);

namespace App\Tests;

use App\Lab\Deliveries;
use App\Lab\Faults;
use App\Ordering\Orders;
use App\Runtime\Service;
use PHPUnit\Framework\Attributes\TestWith;

final class LoadTest extends ShopTestCase
{
    #[TestWith([true, 0])]
    #[TestWith([false, 1])]
    public function testOnlyAnAtomicReservationSurvivesACompetitor(bool $atomic, int $oversold): void
    {
        $shop = $this->api('POST', '', ['stock' => 1], 201)['id'];
        $this->breakShop($shop, atomicStock: $atomic);
        $this->api('POST', "/$shop/orders", ['quantity' => 1], 202);
        $inventory = $this->databases()->of(Service::Inventory);
        $inventory->executeStatement(
            "CREATE TRIGGER competitor AFTER INSERT ON inbox WHEN NOT EXISTS (SELECT 1 FROM reservations WHERE order_id = 'other')
             BEGIN INSERT INTO reservations (shop_id, order_id, quantity) VALUES (NEW.shop_id, 'other', 1); END",
        );
        try {
            $this->work();
        } finally {
            $inventory->executeStatement('DROP TRIGGER competitor');
        }

        self::assertSame(1 + $oversold, (int) $inventory->fetchOne('SELECT SUM(quantity) FROM reservations'));
        self::assertSame($atomic ? 'out_of_stock' : null, $this->api('GET', "/$shop")['orders'][0]['reason']);
    }

    public function testReportsOversoldStock(): void
    {
        $shop = $this->api('POST', '', ['stock' => 1], 201)['id'];
        $order = $this->api('POST', "/$shop/orders", ['quantity' => 1], 202)['orderId'];
        $this->work();
        $before = $this->api('GET', "/$shop");
        self::assertTrue($before['consistent']);
        $this->databases()->of(Service::Inventory)->insert('reservations', ['shop_id' => $shop, 'order_id' => $order, 'quantity' => 1]);

        $snapshot = $this->api('GET', "/$shop");
        self::assertSame(['initial' => 1, 'available' => 0, 'reserved' => 0, 'sold' => 2, 'oversold' => 1], $snapshot['stock']);
        self::assertFalse($snapshot['consistent']);
    }

    public function testRunsABurstOnThePool(): void
    {
        $shop = $this->openShop();
        $this->breakShop($shop, consumers: Faults::POOL);
        $burst = $this->api('POST', "/$shop/bursts", ['size' => 4, 'quantity' => 2], 202);
        self::assertSame([4, 4, 3, true, null], [$burst['size'], $burst['accepted'], $burst['consumers'], $burst['breaker'], $burst['durationMs']]);
        self::assertSame(4, $this->service(Deliveries::class)->metrics($shop)['inventory']['queued']);

        self::assertSame(0, $this->pending('inventory'));
        self::assertSame(4, $this->pending('inventory_pool'));
        $this->work();

        $snapshot = $this->api('GET', "/$shop");
        self::assertSame(array_fill(0, 4, 'completed'), array_column($snapshot['orders'], 'status'));
        self::assertTrue($snapshot['consistent']);
        self::assertIsInt($snapshot['bursts'][0]['durationMs']);
        self::assertSame([0, 0, 0, 4, 0], array_values(\array_slice($snapshot['metrics']['payment'], 0, 5)));
        self::assertGreaterThanOrEqual($snapshot['metrics']['payment']['waitP50Ms'], $snapshot['metrics']['payment']['waitP95Ms']);
    }

    /** @param array<string, int> $body */
    #[TestWith([['size' => 1, 'quantity' => 1]])]
    #[TestWith([['size' => 11, 'quantity' => 1]])]
    #[TestWith([['size' => 5]])]
    #[TestWith([['size' => 5, 'quantity' => 4]])]
    public function testInvalidBurst(array $body): void
    {
        self::assertSame(['error' => 'invalid_input'], $this->api('POST', '/'.$this->openShop().'/bursts', $body, 422));
    }

    public function testAdmissionTurnsOrdersAwayAtTheDoor(): void
    {
        $shop = $this->openShop();
        $this->breakShop($shop, admission: true);
        self::assertSame(5, $this->api('POST', "/$shop/bursts", ['size' => 8, 'quantity' => 1], 202)['accepted']);
        self::assertSame(['error' => 'shop_busy'], $this->api('POST', "/$shop/orders", ['quantity' => 1], 429));
        self::assertSame('1', $this->client->getResponse()->headers->get('Retry-After'));
        $refused = $this->api('POST', "/$shop/bursts", ['size' => 2, 'quantity' => 1], 202);
        self::assertSame([0, 0], [$refused['accepted'], $refused['durationMs']]);
    }

    /** @param array<string, int> $body */
    #[TestWith(['orders', ['quantity' => 1], false])]
    #[TestWith(['orders', ['quantity' => 1], true])]
    #[TestWith(['bursts', ['size' => 2, 'quantity' => 1], false])]
    #[TestWith(['bursts', ['size' => 2, 'quantity' => 1], true])]
    public function testAFullShopReportsTheOrderLimitEvenWhenItIsBusy(string $path, array $body, bool $admission): void
    {
        $shop = $this->openShop();
        $this->breakShop($shop, admission: $admission);
        for ($number = 1; $number <= Orders::LIMIT; ++$number) {
            $this->databases()->of(Service::Ordering)->insert('orders', ['id' => "$number", 'shop_id' => $shop, 'number' => $number, 'quantity' => 1, 'total_cents' => 1, 'status' => 'placed', 'created_at' => '']);
        }

        self::assertSame(['error' => 'order_limit'], $this->api('POST', "/$shop/$path", $body, 429));
        self::assertFalse($this->client->getResponse()->headers->has('Retry-After'));
        self::assertSame([], $this->api('GET', "/$shop")['bursts']);
    }

    public function testAdmissionLetsOrdersInAgainWhenTheQueueIsEmpty(): void
    {
        $shop = $this->openShop();
        $this->breakShop($shop, admission: true);
        $this->api('POST', "/$shop/bursts", ['size' => 5, 'quantity' => 1], 202);
        $this->work();
        $this->api('POST', "/$shop/orders", ['quantity' => 1], 202);
        $this->work();
        self::assertSame(array_fill(0, 6, 'completed'), array_column($this->api('GET', "/$shop")['orders'], 'status'));
    }

    public function testTheBreakerStopsCallingADeadBank(): void
    {
        $shop = $this->openShop();
        $this->breakShop($shop, bankTimeout: true);
        $this->api('POST', "/$shop/orders", ['quantity' => 1], 202);
        $this->work();

        $snapshot = $this->api('GET', "/$shop");
        self::assertSame('cancelled', $snapshot['orders'][0]['status']);
        self::assertSame(['open', 3, 1], [$snapshot['bank']['state'], $snapshot['bank']['calls'], $snapshot['bank']['rejected']]);
        self::assertGreaterThan(0, $snapshot['bank']['lostMs']);

        $this->databases()->of(Service::Payment)->executeStatement('UPDATE breakers SET opened_at = opened_at - 5000');
        self::assertSame('half_open', $this->api('GET', "/$shop")['bank']['state']);
        $this->breakShop($shop);
        $this->api('POST', "/$shop/orders", ['quantity' => 1], 202);
        $this->work();
        $snapshot = $this->api('GET', "/$shop");
        self::assertSame('completed', $snapshot['orders'][0]['status']);
        self::assertSame(['closed', 4], [$snapshot['bank']['state'], $snapshot['bank']['calls']]);
    }

    public function testAFailedTrialOpensTheBreakerAgain(): void
    {
        $shop = $this->openShop();
        $this->breakShop($shop, bankTimeout: true);
        $this->api('POST', "/$shop/orders", ['quantity' => 1], 202);
        $this->work();
        $this->databases()->of(Service::Payment)->executeStatement('UPDATE breakers SET opened_at = opened_at - 5000');
        $this->api('POST', "/$shop/orders", ['quantity' => 1], 202);
        $this->work();

        $bank = $this->api('GET', "/$shop")['bank'];
        self::assertSame(['open', 4, 4], [$bank['state'], $bank['calls'], $bank['rejected']]);
    }

    public function testWithoutTheBreakerEveryAttemptWaitsForTheBank(): void
    {
        $shop = $this->openShop();
        $this->breakShop($shop, bankTimeout: true, breaker: false);
        $this->api('POST', "/$shop/orders", ['quantity' => 1], 202);
        $this->work();

        $bank = $this->api('GET', "/$shop")['bank'];
        self::assertSame(['closed', 4, 0], [$bank['state'], $bank['calls'], $bank['rejected']]);
        self::assertSame(0, (int) $this->databases()->of(Service::Payment)->fetchOne('SELECT failures FROM breakers'));
    }

    public function testMeasuresHowLongMessagesWaitForAConsumer(): void
    {
        $shop = $this->openShop();
        $now = (int) (microtime(true) * 1000);
        foreach ([10, 20, 30, 40, 1000] as $index => $wait) {
            $this->databases()->lab()->insert('deliveries', [
                'id' => "$index", 'attempt' => 1, 'shop_id' => $shop, 'order_id' => 'order', 'message_id' => "$index", 'service' => 'payment', 'message' => 'ChargePayment',
                'queued_at' => $now - 9000, 'available_at' => $now - 5000, 'started_at' => $now - 5000 + $wait, 'finished_at' => $now, 'outcome' => 'handled',
            ]);
        }
        $this->databases()->lab()->executeStatement("UPDATE deliveries SET finished_at = ? WHERE id = '0'", [$now - 61_000]);

        $payment = $this->service(Deliveries::class)->metrics($shop)['payment'];
        self::assertSame([4, 30, 1000], [$payment['finished'], $payment['waitP50Ms'], $payment['waitP95Ms']]);
    }

    public function testAnIgnoredDuplicateDoesNotCallTheBank(): void
    {
        $shop = $this->openShop();
        $this->breakShop($shop, duplicates: true);
        $this->api('POST', "/$shop/orders", ['quantity' => 1], 202);
        $this->work();

        self::assertSame(1, $this->api('GET', "/$shop")['bank']['calls']);
    }
}
