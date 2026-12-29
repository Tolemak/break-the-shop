<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Messages\ChargePayment;
use App\Runtime\Broker;
use App\Runtime\Heartbeats;
use App\Runtime\Outbox;
use App\Runtime\Service;
use App\Tests\ShopTestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;

final class ReadyControllerTest extends ShopTestCase
{
    public function testAnIdleWorkerReportsThatItIsAlive(): void
    {
        self::assertSame(0, $this->service(Heartbeats::class)->last('worker'));
        $this->work();

        self::assertGreaterThanOrEqual(time() - 5, $this->service(Heartbeats::class)->last('worker'));
    }

    public function testTheWebServerSendsAMessageWithoutPosingAsAWorker(): void
    {
        $this->api('POST', '/'.$this->openShop().'/orders', ['quantity' => 1], 202);

        self::assertSame(0, $this->service(Heartbeats::class)->last('worker'));
    }

    public function testAWorkerReportsBeforeEveryMessageOfALongSweep(): void
    {
        $shop = $this->openShop();
        $this->service(Outbox::class)->store(Service::Ordering, [
            ChargePayment::about($shop, 'one', 1, 1, 4900),
            ChargePayment::about($shop, 'two', 2, 1, 4900),
        ]);
        $this->databases()->of(Service::Ordering)->executeStatement('UPDATE outbox SET created_at = 0');

        self::assertSame([true, true], $this->reportsDuringWork());
    }

    public function testAWorkerReportsWhenItTakesFailsAndSendsAMessage(): void
    {
        $shop = $this->openShop();
        $this->breakShop($shop, ['inventory']);
        $this->api('POST', "/$shop/orders", ['quantity' => 1], 202);

        self::assertSame(array_fill(0, 10, true), $this->reportsDuringWork());
        self::assertSame('cancelled', $this->api('GET', "/$shop")['orders'][0]['status']);
    }

    /** @param list<string> $silent */
    #[TestWith([[], true, 200, '{"status":"ok","failed":[]}'])]
    #[TestWith([['payment'], true, 503, '{"status":"unavailable","failed":["payment"]}'])]
    #[TestWith([['ordering', 'pool-2'], false, 503, '{"status":"unavailable","failed":["ordering","pool-2","rabbitmq"]}'])]
    public function testReportsWhatDoesNotWork(array $silent, bool $broker, int $status, string $body): void
    {
        $this->brokerAnswers($broker);
        touch($this->dataDirectory().'/web.started', time() - 600);
        foreach (array_diff(['ordering', 'inventory', 'payment', 'shipping', 'pool-1', 'pool-2'], $silent) as $worker) {
            new Heartbeats($this->dataDirectory(), $worker)->beat();
        }
        $this->client->request('GET', '/ready');

        self::assertResponseStatusCodeSame($status);
        self::assertSame($body, $this->client->getResponse()->getContent());
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));
    }

    public function testLimitsReadsBecauseEachOneOpensAConnection(): void
    {
        $this->brokerAnswers(true);
        for ($i = 0; $i < 30; ++$i) {
            $this->client->request('GET', '/ready');
            self::assertResponseStatusCodeSame(503);
        }
        $this->client->request('GET', '/ready');

        self::assertResponseStatusCodeSame(429);
        self::assertGreaterThan(0, (int) $this->client->getResponse()->headers->get('Retry-After'));
    }

    /** @return list<bool> for each message taken, failed or sent: did the worker, silent until then, report */
    private function reportsDuringWork(): array
    {
        $dispatcher = $this->service(EventDispatcherInterface::class, 'event_dispatcher');
        $file = $this->dataDirectory().'/worker.alive';
        $reports = [];
        $silence = static function () use ($file): void {
            touch($file, time() - 70);
        };
        $check = static function () use ($file, &$reports): void {
            clearstatcache();
            $reports[] = filemtime($file) >= time() - 5;
        };
        $events = [WorkerMessageReceivedEvent::class, WorkerMessageFailedEvent::class, SendMessageToTransportsEvent::class];
        foreach ($events as $event) {
            $dispatcher->addListener($event, $silence, 1000);
            $dispatcher->addListener($event, $check, -1000);
        }
        try {
            $this->work();
        } finally {
            foreach ($events as $event) {
                $dispatcher->removeListener($event, $silence);
                $dispatcher->removeListener($event, $check);
            }
        }

        return $reports;
    }

    private function dataDirectory(): string
    {
        $directory = static::getContainer()->getParameter('shop.data_dir');
        self::assertIsString($directory);

        return $directory;
    }

    private function brokerAnswers(bool $reachable): void
    {
        static::getContainer()->set(Broker::class, new Broker('', static fn (): bool => $reachable));
    }
}
