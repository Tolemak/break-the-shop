<?php

declare(strict_types=1);

namespace App\Tests;

use App\Lab\Faults;
use App\Lab\Shops;
use App\Runtime\Databases;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Worker;

abstract class ShopTestCase extends WebTestCase
{
    protected KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->service(CacheItemPoolInterface::class, 'cache.rate_limiter')->clear();
        $directory = static::getContainer()->getParameter('shop.data_dir');
        self::assertIsString($directory);
        array_map(unlink(...), glob($directory.'/*.alive') ?: []);
        foreach (glob($directory.'/*.sqlite') ?: [] as $file) {
            $database = new \PDO('sqlite:'.$file);
            foreach (['orders', 'reservations', 'entries', 'shipments', 'saga_steps', 'bursts', 'breakers', 'bank_waits', 'parked', 'inbox', 'outbox', 'timeline', 'deliveries', 'shops'] as $table) {
                $found = $database->query("SELECT 1 FROM sqlite_master WHERE name = '$table'");
                if (false !== $found && false !== $found->fetch()) {
                    $database->exec('DELETE FROM '.$table);
                }
            }
        }
    }

    protected function databases(): Databases
    {
        return $this->service(Databases::class);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    protected function service(string $class, ?string $id = null): object
    {
        $service = static::getContainer()->get($id ?? $class);
        self::assertInstanceOf($class, $service);

        return $service;
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    protected function api(string $method, string $path, ?array $body = null, int $status = 200): array
    {
        $this->client->request($method, '/api/shops'.$path, content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame($status);

        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    protected function openShop(): string
    {
        return $this->api('POST', '', status: 201)['id'];
    }

    /** @param list<string> $down */
    protected function breakShop(string $shop, array $down = [], bool|int ...$switches): void
    {
        $faults = Faults::fromInput([
            ...new Faults()->jsonSerialize(),
            ...$switches,
            'down' => ['inventory' => \in_array('inventory', $down, true), 'payment' => \in_array('payment', $down, true), 'shipping' => \in_array('shipping', $down, true)],
        ]);
        self::assertNotNull($faults);
        $this->service(Shops::class)->setFaults($shop, $faults);
    }

    protected function pending(string $transport): int
    {
        return \count(iterator_to_array($this->service(InMemoryTransport::class, 'messenger.transport.'.$transport)->get(100)));
    }

    protected function work(int $limit = 200): void
    {
        $dispatcher = $this->service(EventDispatcherInterface::class, 'event_dispatcher');
        $receivers = [];
        foreach (['ordering', 'inventory', 'inventory_pool', 'payment', 'payment_pool', 'shipping'] as $transport) {
            $receivers[$transport] = $this->service(ReceiverInterface::class, 'messenger.transport.'.$transport);
        }
        $worker = new Worker($receivers, $this->service(MessageBusInterface::class), $dispatcher);
        $rounds = 0;
        $stop = static function (WorkerRunningEvent $event) use (&$rounds, $limit): void {
            if ($event->isWorkerIdle() || ++$rounds >= $limit) {
                $event->getWorker()->stop();
            }
        };
        $dispatcher->addListener(WorkerRunningEvent::class, $stop);
        try {
            $worker->run(['sleep' => 0]);
        } finally {
            $dispatcher->removeListener(WorkerRunningEvent::class, $stop);
        }
    }

    /**
     * @param array<string, mixed> $snapshot
     *
     * @return list<string>
     */
    protected static function kinds(array $snapshot, string $message): array
    {
        $events = array_filter($snapshot['events'], static fn (array $event): bool => $event['message'] === $message);

        return array_column($events, 'kind');
    }
}
