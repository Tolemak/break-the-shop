<?php

declare(strict_types=1);

namespace App\Tests;

use App\Inventory\Stock;
use App\Lab\Faults;
use App\Lab\Shops;
use App\Messages\ChargePayment;
use App\Messages\StepFailed;
use App\Ordering\Orders;
use App\Ordering\OrderStatus;
use App\Payment\Ledger;
use App\Runtime\MessageRunner;
use App\Runtime\Outbox;
use App\Runtime\Service;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;

final class SagaTest extends ShopTestCase
{
    public function testCompletesAnOrder(): void
    {
        $shop = $this->openShop();
        $this->api('POST', "/$shop/orders", ['quantity' => 2], 202);
        $this->work();

        $snapshot = $this->api('GET', "/$shop");
        self::assertSame('completed', $snapshot['orders'][0]['status']);
        self::assertSame(['initial' => 20, 'available' => 18, 'reserved' => 0, 'sold' => 2, 'oversold' => 0], $snapshot['stock']);
        self::assertSame(['chargedCents' => 9800, 'refundedCents' => 0, 'expectedCents' => 9800], $snapshot['ledger']);
        self::assertTrue($snapshot['settled']);
        self::assertTrue($snapshot['consistent']);
        self::assertSame(['published', 'delivered', 'handled'], self::kinds($snapshot, 'ChargePayment'));
        self::assertSame([], $this->api('GET', "/$shop?after=".$snapshot['cursor'])['events']);
    }

    #[TestWith(['inventory', 'inventory_down', 0])]
    #[TestWith(['payment', 'payment_down', 0])]
    #[TestWith(['shipping', 'shipping_down', 4900])]
    public function testUndoesAnOrderWhenAServiceStaysDown(string $service, string $reason, int $refunded): void
    {
        $shop = $this->openShop();
        $this->breakShop($shop, [$service]);
        $this->api('POST', "/$shop/orders", ['quantity' => 1], 202);
        $this->work();

        $snapshot = $this->api('GET', "/$shop");
        self::assertSame('cancelled', $snapshot['orders'][0]['status']);
        self::assertSame($reason, $snapshot['orders'][0]['reason']);
        self::assertSame($refunded, $snapshot['orders'][0]['refundedCents']);
        self::assertSame(20, $snapshot['stock']['available']);
        self::assertTrue($snapshot['consistent']);
        $kinds = array_count_values(array_column($snapshot['events'], 'kind'));
        self::assertSame([4, 3, 1], [$kinds['failed'], $kinds['retry_scheduled'], $kinds['gave_up']]);
    }

    public function testCompensationWaitsForTheServiceToComeBack(): void
    {
        $shop = $this->openShop();
        $this->breakShop($shop, ['payment', 'shipping']);
        $this->breakShop($shop, ['shipping']);
        $this->api('POST', "/$shop/orders", ['quantity' => 1], 202);
        $this->work(4);
        $this->breakShop($shop, ['payment', 'shipping']);
        $this->work(60);
        $order = $this->service(Orders::class)->ofShop($shop)[0]['order'];
        self::assertSame(OrderStatus::Compensating, $order->status);

        $this->breakShop($shop);
        $this->work();
        $snapshot = $this->api('GET', "/$shop");
        self::assertSame('cancelled', $snapshot['orders'][0]['status']);
        self::assertTrue($snapshot['consistent']);
    }

    public function testIgnoresDuplicatesWithTheInbox(): void
    {
        $shop = $this->openShop();
        $this->breakShop($shop, duplicates: true);
        $this->api('POST', "/$shop/orders", ['quantity' => 1], 202);
        $this->work();

        $snapshot = $this->api('GET', "/$shop");
        self::assertSame(4900, $snapshot['ledger']['chargedCents']);
        self::assertTrue($snapshot['consistent']);
        self::assertContains('duplicate_ignored', self::kinds($snapshot, 'ChargePayment'));
    }

    public function testChargesTwiceWithoutTheInbox(): void
    {
        $shop = $this->openShop();
        $this->breakShop($shop, duplicates: true, deduplication: false);
        $this->api('POST', "/$shop/orders", ['quantity' => 1], 202);
        $this->work();

        $snapshot = $this->api('GET', "/$shop");
        self::assertSame('completed', $snapshot['orders'][0]['status']);
        self::assertSame(9800, $snapshot['ledger']['chargedCents']);
        self::assertFalse($snapshot['consistent']);
        self::assertContains('duplicate_applied', self::kinds($snapshot, 'ChargePayment'));
    }

    public function testDuplicatedFailureIsReportedOnce(): void
    {
        $shop = $this->openShop();
        $this->breakShop($shop, ['payment'], duplicates: true, deduplication: false);
        $this->api('POST', "/$shop/orders", ['quantity' => 1], 202);
        $this->work();

        $snapshot = $this->api('GET', "/$shop");
        self::assertSame('cancelled', $snapshot['orders'][0]['status']);
        self::assertTrue($snapshot['consistent']);
        self::assertCount(1, array_keys(self::kinds($snapshot, 'ChargePayment'), 'gave_up', true));
    }

    public function testRejectsAnOrderAboveTheStock(): void
    {
        $shop = $this->openShop();
        for ($i = 0; $i < 7; ++$i) {
            $this->api('POST', "/$shop/orders", ['quantity' => 3], 202);
            $this->work();
        }

        $snapshot = $this->api('GET', "/$shop");
        self::assertSame('out_of_stock', $snapshot['orders'][0]['reason']);
        self::assertSame(2, $snapshot['stock']['available']);
        self::assertTrue($snapshot['consistent']);
    }

    public function testALateCopyOfAnAbandonedCommandDoesNothing(): void
    {
        $shop = $this->openShop();
        $this->breakShop($shop, deduplication: false);
        $order = $this->api('POST', "/$shop/orders", ['quantity' => 1], 202)['orderId'];
        $command = ChargePayment::about($shop, $order, 1, 1, 4900);
        $runner = $this->service(MessageRunner::class);
        self::assertTrue($runner->abandon(Service::Payment, $command));
        self::assertFalse($runner->abandon(Service::Payment, $command));
        $this->service(SenderInterface::class, 'messenger.transport.payment')->send(new Envelope($command));
        $this->work();

        self::assertSame(0, $this->service(Ledger::class)->byOrder($shop)[$order]['charged'] ?? 0);
        self::assertSame(['duplicate_ignored'], array_values(array_intersect(self::kinds($this->api('GET', "/$shop"), 'ChargePayment'), ['duplicate_ignored', 'duplicate_applied'])));
    }

    public function testSweepsMessagesLeftInTheOutbox(): void
    {
        $shop = $this->openShop();
        $outbox = $this->service(Outbox::class);
        $outbox->store(Service::Ordering, [ChargePayment::about($shop, 'order', 1, 1, 4900)]);
        self::assertSame(0, $outbox->sweep(Service::Ordering, 60));
        self::assertSame(1, $outbox->sweep(Service::Ordering, 0));
        self::assertSame(0, $outbox->sweep(Service::Ordering, 0));
        $this->work();
        self::assertSame(4900, $this->service(Ledger::class)->byOrder($shop)['order']['charged']);
    }

    public function testWithoutTheOutboxAWorkerThatDiesLeavesAPaidOrderStuck(): void
    {
        $shop = $this->openShop();
        $this->breakShop($shop, crash: true, outbox: false);
        $this->api('POST', "/$shop/orders", ['quantity' => 1], 202);
        $this->work();
        self::assertSame(0, $this->service(Outbox::class)->sweep(Service::Payment, 0));
        $this->work();

        $snapshot = $this->api('GET', "/$shop");
        self::assertSame(['stock_reserved', 4900], [$snapshot['orders'][0]['status'], $snapshot['orders'][0]['chargedCents']]);
        self::assertFalse($snapshot['settled']);
        self::assertSame(['published', 'delivered', 'handled', 'worker_died'], self::kinds($snapshot, 'ChargePayment'));
        self::assertSame([], self::kinds($snapshot, 'PaymentCharged'));
    }

    public function testWithTheOutboxTheSweepSendsTheReplyOfADeadWorker(): void
    {
        $shop = $this->openShop();
        $this->breakShop($shop, crash: true);
        $this->api('POST', "/$shop/orders", ['quantity' => 1], 202);
        $this->work();
        self::assertSame('stock_reserved', $this->api('GET', "/$shop")['orders'][0]['status']);
        self::assertSame(1, $this->service(Outbox::class)->sweep(Service::Payment, 0));
        $this->work();

        $snapshot = $this->api('GET', "/$shop");
        self::assertSame(['completed', 4900], [$snapshot['orders'][0]['status'], $snapshot['orders'][0]['chargedCents']]);
        self::assertTrue($snapshot['consistent']);
        self::assertSame(['published', 'delivered', 'handled', 'worker_died'], self::kinds($snapshot, 'ChargePayment'));
        self::assertSame(['published', 'delivered', 'handled'], self::kinds($snapshot, 'PaymentCharged'));
    }

    public function testADyingWorkerLosesNoReplyButThePayment(): void
    {
        $shop = $this->openShop();
        $this->breakShop($shop, ['shipping'], outbox: false);
        $this->api('POST', "/$shop/orders", ['quantity' => 1], 202);
        $this->work(4);
        $this->breakShop($shop, ['shipping'], crash: true, outbox: false);
        $this->work();

        $snapshot = $this->api('GET', "/$shop");
        self::assertSame(['cancelled', 4900], [$snapshot['orders'][0]['status'], $snapshot['orders'][0]['refundedCents']]);
        self::assertTrue($snapshot['consistent']);
        self::assertNotContains('worker_died', array_column($snapshot['events'], 'kind'));
    }

    public function testWithoutTheOutboxNoReplyIsStored(): void
    {
        $shop = $this->openShop();
        $this->breakShop($shop, outbox: false);
        $payment = $this->databases()->of(Service::Payment);
        $payment->executeStatement("CREATE TRIGGER stored BEFORE INSERT ON outbox BEGIN SELECT RAISE(ABORT, 'stored'); END");
        try {
            $this->api('POST', "/$shop/orders", ['quantity' => 1], 202);
            $this->work();
        } finally {
            $payment->executeStatement('DROP TRIGGER stored');
        }

        self::assertSame('completed', $this->api('GET', "/$shop")['orders'][0]['status']);
    }

    public function testAWorkerFinishesAnOrderOfAShopStoredBeforeTheOutboxSwitches(): void
    {
        $shop = $this->openShop();
        $this->api('POST', "/$shop/orders", ['quantity' => 1], 202);
        $faults = array_diff_key(new Faults()->jsonSerialize(), ['crash' => 0, 'outbox' => 0]);
        $this->databases()->lab()->update('shops', ['faults' => json_encode($faults, \JSON_THROW_ON_ERROR)], ['id' => $shop]);
        $this->work();

        self::assertSame('completed', $this->api('GET', "/$shop")['orders'][0]['status']);
    }

    #[TestWith([true, 1])]
    #[TestWith([false, 0])]
    public function testTheOutboxSwitchAlsoCoversAFailedStep(bool $outbox, int $stored): void
    {
        $shop = $this->openShop();
        $this->breakShop($shop, outbox: $outbox);
        $payment = $this->databases()->of(Service::Payment);
        $failure = $this->service(MessageRunner::class)->giveUp($payment, Service::Payment, ChargePayment::about($shop, 'order', 1, 1, 4900));

        self::assertInstanceOf(StepFailed::class, $failure);
        self::assertSame($stored, (int) $payment->fetchOne('SELECT COUNT(*) FROM outbox'));
    }

    public function testWithoutTheOutboxAFailedStepStillUndoesTheOrder(): void
    {
        $shop = $this->openShop();
        $this->breakShop($shop, ['payment'], outbox: false);
        $this->api('POST', "/$shop/orders", ['quantity' => 1], 202);
        $this->work();

        $snapshot = $this->api('GET', "/$shop");
        self::assertSame(['cancelled', 'payment_down'], [$snapshot['orders'][0]['status'], $snapshot['orders'][0]['reason']]);
        self::assertTrue($snapshot['consistent']);
    }

    #[TestWith([true, true, true, 4900, 1])]
    #[TestWith([true, true, false, 4900, 1])]
    #[TestWith([true, false, true, 9800, 2])]
    #[TestWith([true, false, false, 9800, 2])]
    #[TestWith([false, false, true, 4900, 1])]
    #[TestWith([false, false, false, 4900, 1])]
    public function testASecondDeliveryAfterTheCrashChargesAgainOnlyWithoutTheInbox(bool $duplicates, bool $deduplication, bool $outbox, int $charged, int $deaths): void
    {
        $shop = $this->openShop();
        $this->breakShop($shop, crash: true, duplicates: $duplicates, deduplication: $deduplication, outbox: $outbox);
        $this->api('POST', "/$shop/orders", ['quantity' => 1], 202);
        $this->work();
        self::assertSame($outbox ? $deaths : 0, $this->service(Outbox::class)->sweep(Service::Payment, 0));
        $this->work();

        $snapshot = $this->api('GET', "/$shop");
        self::assertSame([$outbox ? 'completed' : 'stock_reserved', $charged], [$snapshot['orders'][0]['status'], $snapshot['ledger']['chargedCents']]);
        self::assertSame($outbox, $snapshot['settled']);
        self::assertSame($outbox && 4900 === $charged, $snapshot['consistent']);
        self::assertCount($deaths, array_keys(self::kinds($snapshot, 'ChargePayment'), 'worker_died', true));
    }

    public function testABrokenReplyNeverReleasesPaidStock(): void
    {
        $shop = $this->openShop();
        $order = $this->api('POST', "/$shop/orders", ['quantity' => 1], 202)['orderId'];
        $orders = $this->databases()->of(Service::Ordering);
        $orders->executeStatement("CREATE TRIGGER broken BEFORE UPDATE ON orders WHEN NEW.status = 'paid' BEGIN SELECT RAISE(ABORT, 'broken'); END");
        try {
            $this->work(60);
        } finally {
            $orders->executeStatement('DROP TRIGGER broken');
        }
        self::assertSame(OrderStatus::StockReserved, $this->service(Orders::class)->ofShop($shop)[0]['order']->status);
        self::assertSame([$order => 1], $this->service(Stock::class)->byOrder($shop));

        $this->work();
        $snapshot = $this->api('GET', "/$shop");
        self::assertSame('completed', $snapshot['orders'][0]['status']);
        self::assertTrue($snapshot['consistent']);
    }

    public function testLimitsOrdersPerShop(): void
    {
        $shop = $this->openShop();
        for ($number = 1; $number <= Orders::LIMIT; ++$number) {
            $this->databases()->of(Service::Ordering)->insert('orders', ['id' => "$number", 'shop_id' => $shop, 'number' => $number, 'quantity' => 1, 'total_cents' => 1, 'status' => 'cancelled', 'created_at' => '', 'finished_at' => 1]);
        }
        self::assertSame(['error' => 'order_limit'], $this->api('POST', "/$shop/orders", ['quantity' => 1], 429));
        self::assertFalse($this->client->getResponse()->headers->has('Retry-After'));
    }

    public function testForgetsExpiredShops(): void
    {
        $shop = $this->openShop();
        $this->api('POST', "/$shop/orders", ['quantity' => 1], 202);
        $this->databases()->lab()->executeStatement('UPDATE shops SET created_at = 0');
        $this->api('GET', "/$shop", status: 404);
        self::assertSame(1, $this->service(Shops::class)->removeExpired());
        self::assertSame(0, (int) $this->databases()->of(Service::Ordering)->fetchOne('SELECT COUNT(*) FROM orders'));
        $this->work();
        self::assertSame(0, (int) $this->databases()->of(Service::Inventory)->fetchOne('SELECT COUNT(*) FROM reservations'));
    }
}
