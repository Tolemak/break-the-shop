<?php

declare(strict_types=1);

namespace App\Tests;

use App\Lab\Deliveries;
use App\Lab\EventKind;
use App\Messages\ChargePayment;
use App\Runtime\Databases;
use App\Runtime\DeliveryError;
use App\Runtime\Outbox;
use App\Runtime\Parking;
use App\Runtime\Service;
use Pdo\Sqlite;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;

final class ObservabilityTest extends ShopTestCase
{
    public function testTracesAnOrderAcrossServices(): void
    {
        $shop = $this->openShop();
        $order = $this->api('POST', "/$shop/orders", ['quantity' => 1], 202)['orderId'];
        $waiting = $this->service(Deliveries::class)->ofOrder($shop, $order)[0];
        self::assertSame([null, null, null, null], [$waiting['startedAt'], $waiting['finishedAt'], $waiting['outcome'], $waiting['causationId']]);
        $this->work();

        $trace = $this->api('GET', "/$shop/orders/$order");
        self::assertSame($order, $trace['order']['id']);
        self::assertSame(
            ['ReserveStock', 'StockReserved', 'ChargePayment', 'PaymentCharged', 'CreateShipment', 'ShipmentCreated'],
            array_column($trace['spans'], 'message'),
        );
        foreach ($trace['spans'] as $index => $span) {
            self::assertSame(0 === $index ? null : $trace['spans'][$index - 1]['messageId'], $span['causationId']);
            self::assertSame(['handled', 1, 'worker', null], [$span['outcome'], $span['attempt'], $span['consumer'], $span['error']]);
            self::assertLessThanOrEqual($span['startedAt'], $span['queuedAt']);
            self::assertLessThanOrEqual($span['finishedAt'], $span['startedAt']);
        }
        self::assertSame(['PlaceOrder', 'StockReserved', 'PaymentCharged', 'ShipmentCreated'], array_column($trace['saga'], 'trigger'));
        self::assertSame([null, 'placed', 'stock_reserved', 'paid'], array_column($trace['saga'], 'from'));
        self::assertSame(['placed', 'stock_reserved', 'paid', 'completed'], array_column($trace['saga'], 'to'));
        self::assertSame([['ReserveStock'], ['ChargePayment'], ['CreateShipment'], []], array_column($trace['saga'], 'commands'));
    }

    public function testEveryRetryAndCopyIsASpanOfItsOwn(): void
    {
        $shop = $this->openShop();
        $this->breakShop($shop, ['shipping'], duplicates: true);
        $order = $this->api('POST', "/$shop/orders", ['quantity' => 1], 202)['orderId'];
        $this->work();

        $spans = $this->api('GET', "/$shop/orders/$order")['spans'];
        self::assertSame(array_unique(array_column($spans, 'id')), array_column($spans, 'id'));
        $shipping = array_filter($spans, static fn (array $span): bool => 'CreateShipment' === $span['message']);
        self::assertCount(8, $shipping);
        self::assertSame(['service_down'], array_values(array_unique(array_column($shipping, 'error'))));
        $attempts = array_column($shipping, 'attempt');
        sort($attempts);
        self::assertSame([1, 1, 2, 2, 3, 3, 4, 4], $attempts);
        self::assertSame(8, $this->api('GET', "/$shop")['metrics']['shipping']['failed']);
    }

    public function testAPaymentThatEndsDuringTheReadIsStillRunningOrAlreadyCharged(): void
    {
        $shop = $this->openShop();
        $order = $this->api('POST', "/$shop/orders", ['quantity' => 1], 202)['orderId'];
        $this->work();
        $deliveries = $this->service(Deliveries::class);
        $deliveries->sent('copy', ChargePayment::about($shop, $order, 1, 1, 4900), 0);
        $deliveries->started('copy', 1);

        $directory = static::getContainer()->getParameter('shop.data_dir');
        self::assertIsString($directory);
        $worker = new Databases($directory);
        $payment = $this->databases()->of(Service::Payment)->getNativeConnection();
        self::assertInstanceOf(Sqlite::class, $payment);
        $ended = false;
        // The ledger query calls MAX, so the copy ends right after that query has fixed what it sees.
        $payment->createFunction('MAX', static function (int $left, int $right) use (&$ended, $worker, $deliveries, $shop, $order): int {
            if (!$ended) {
                $ended = true;
                $worker->of(Service::Payment)->insert('entries', ['shop_id' => $shop, 'order_id' => $order, 'amount_cents' => 4900]);
                $deliveries->finished('copy', 1, EventKind::DuplicateApplied);
            }

            return max($left, $right);
        }, 2);

        $during = $this->api('GET', "/$shop");
        self::assertSame([4900, 1], [$during['ledger']['chargedCents'], $during['metrics']['payment']['running']]);
        $after = $this->api('GET', "/$shop");
        self::assertSame([9800, 0], [$after['ledger']['chargedCents'], $after['metrics']['payment']['running']]);
    }

    public function testTraceOfAnotherShopIsHidden(): void
    {
        $order = $this->api('POST', '/'.$this->openShop().'/orders', ['quantity' => 1], 202)['orderId'];
        $other = $this->openShop();
        self::assertSame(['error' => 'order_not_found'], $this->api('GET', "/$other/orders/$order", status: 404));
        self::assertSame(['error' => 'shop_not_found'], $this->api('GET', "/$order/orders/$order", status: 404));
    }

    public function testRetriesAParkedMessage(): void
    {
        [$shop, $messageId] = $this->park();
        $snapshot = $this->api('GET', "/$shop");
        self::assertFalse($snapshot['settled']);
        self::assertSame('stock_reserved', $snapshot['orders'][0]['status']);
        self::assertSame(
            ['payment', 'ChargePayment', 1, 4, 'service_down'],
            array_map(static fn (string $key): mixed => $snapshot['parked'][0][$key], ['service', 'message', 'orderNumber', 'attempts', 'error']),
        );
        self::assertContains('parked', self::kinds($snapshot, 'ChargePayment'));

        $this->breakShop($shop, parking: true);
        $this->api('POST', "/$shop/parked/$messageId", ['action' => 'retry'], 202);
        $this->work();
        $this->api('POST', "/$shop/parked/$messageId", ['action' => 'retry'], 404);
        $snapshot = $this->api('GET', "/$shop");
        self::assertSame('completed', $snapshot['orders'][0]['status']);
        self::assertSame([], $snapshot['parked']);
        self::assertTrue($snapshot['consistent']);
    }

    public function testDiscardingAParkedMessageUndoesTheOrder(): void
    {
        [$shop, $messageId] = $this->park();
        $this->api('POST', "/$shop/parked/$messageId", ['action' => 'discard'], 202);
        $this->work();

        $snapshot = $this->api('GET', "/$shop");
        self::assertSame(['cancelled', 'payment_down'], [$snapshot['orders'][0]['status'], $snapshot['orders'][0]['reason']]);
        self::assertSame([], $snapshot['parked']);
        self::assertTrue($snapshot['consistent']);
    }

    #[TestWith(['retry', 'completed'])]
    #[TestWith(['discard', 'cancelled'])]
    public function testWithoutTheOutboxADiscardThatCannotBeSentKeepsTheMessageParked(string $next, string $status): void
    {
        [$shop, $messageId] = $this->park();
        $this->breakShop($shop, parking: true, outbox: false);
        $before = $this->service(Parking::class)->ofShop($shop);
        $this->withoutTheBroker(fn (): array => $this->api('POST', "/$shop/parked/$messageId", ['action' => 'discard'], 503));

        self::assertSame(['error' => 'broker_unreachable'], json_decode((string) $this->client->getResponse()->getContent(), true));
        self::assertSame($before, $this->service(Parking::class)->ofShop($shop));
        self::assertSame('stock_reserved', $this->api('GET', "/$shop")['orders'][0]['status']);
        self::assertSame(0, (int) $this->databases()->of(Service::Payment)->fetchOne('SELECT COUNT(*) FROM inbox'));

        $this->api('POST', "/$shop/parked/$messageId", ['action' => $next], 202);
        $this->work();
        $snapshot = $this->api('GET', "/$shop");
        self::assertSame([$status, []], [$snapshot['orders'][0]['status'], $snapshot['parked']]);
        self::assertTrue($snapshot['consistent']);
    }

    #[TestWith(['discard', true, 'cancelled'])]
    #[TestWith(['retry', true, 'completed'])]
    #[TestWith(['retry', false, 'completed'])]
    public function testAStoredDecisionWaitsForTheBroker(string $action, bool $outbox, string $status): void
    {
        [$shop, $messageId] = $this->park();
        $this->breakShop($shop, parking: true, outbox: $outbox);
        $this->withoutTheBroker(fn (): array => $this->api('POST', "/$shop/parked/$messageId", ['action' => $action], 202));
        self::assertSame([], $this->service(Parking::class)->ofShop($shop));
        self::assertSame(1, $this->service(Outbox::class)->sweep(Service::Payment, 0));
        $this->work();

        self::assertSame($status, $this->api('GET', "/$shop")['orders'][0]['status']);
    }

    public function testALateCopyThatSucceedsClearsTheParkedMessage(): void
    {
        $shop = $this->openShop();
        $this->breakShop($shop, parking: true);
        $order = $this->api('POST', "/$shop/orders", ['quantity' => 1], 202)['orderId'];
        $command = ChargePayment::about($shop, $order, 1, 1, 4900);
        self::assertTrue($this->service(Parking::class)->park(Service::Payment, $command, 4, DeliveryError::ServiceDown));
        $this->service(SenderInterface::class, 'messenger.transport.payment')->send(new Envelope($command));
        $this->work();

        self::assertSame([], $this->service(Parking::class)->ofShop($shop));
        self::assertFalse($this->service(Parking::class)->park(Service::Payment, $command, 4, DeliveryError::ServiceDown));
        self::assertFalse($this->service(Parking::class)->discard($shop, $command->messageId));
    }

    public function testParkedMessagesArePrivateAndValidated(): void
    {
        [$shop, $messageId] = $this->park();
        self::assertSame(['error' => 'invalid_input'], $this->api('POST', "/$shop/parked/$messageId", ['action' => 'delete'], 422));
        $other = $this->openShop();
        self::assertSame(['error' => 'message_not_found'], $this->api('POST', "/$other/parked/$messageId", ['action' => 'discard'], 404));
        self::assertCount(1, $this->service(Parking::class)->ofShop($shop));
    }

    /** @param \Closure(): mixed $action */
    private function withoutTheBroker(\Closure $action): void
    {
        $dispatcher = $this->service(EventDispatcherInterface::class, 'event_dispatcher');
        $fail = static fn () => throw new TransportException('The broker is down');
        $dispatcher->addListener(SendMessageToTransportsEvent::class, $fail);
        try {
            $action();
        } finally {
            $dispatcher->removeListener(SendMessageToTransportsEvent::class, $fail);
        }
    }

    /** @return array{string, string} */
    private function park(): array
    {
        $shop = $this->openShop();
        $this->breakShop($shop, ['payment'], duplicates: true, parking: true);
        $this->api('POST', "/$shop/orders", ['quantity' => 1], 202);
        $this->work();
        self::assertSame(1, (int) $this->databases()->of(Service::Payment)->fetchOne('SELECT COUNT(*) FROM parked'));

        return [$shop, $this->api('GET', "/$shop")['parked'][0]['messageId']];
    }
}
