<?php

declare(strict_types=1);

namespace App\Tests;

use App\Runtime\Outbox;
use App\Runtime\Service;
use Jwage\PhpAmqpLibMessengerBundle\RetryFactory;
use Jwage\PhpAmqpLibMessengerBundle\Transport\AmqpConnectionFactory;
use Jwage\PhpAmqpLibMessengerBundle\Transport\AmqpTransportFactory;
use Jwage\PhpAmqpLibMessengerBundle\Transport\ConnectionFactory;
use Jwage\PhpAmqpLibMessengerBundle\Transport\DsnParser;
use PhpAmqpLib\Exception\AMQPConnectionBlockedException;
use PhpAmqpLib\Exception\AMQPProtocolChannelException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\TransportInterface;

final class OutboxTest extends ShopTestCase
{
    /** @return iterable<string, array{\Closure(Envelope): Envelope}> */
    public static function brokerFailures(): iterable
    {
        yield 'no connection' => [static function (Envelope $envelope): Envelope {
            $factory = new AmqpTransportFactory(new ConnectionFactory(new DsnParser(), new RetryFactory(), new AmqpConnectionFactory()));

            return $factory->createTransport('phpamqplib://guest:guest@127.0.0.1:1/%2f/shop', ['retry_wait_time' => 0], new PhpSerializer())->send($envelope);
        }];
        yield 'channel closed by the broker' => [static fn (Envelope $envelope): Envelope => throw new AMQPProtocolChannelException(404, 'NOT_FOUND', [60, 40])];
        yield 'connection blocked by the broker' => [static fn (Envelope $envelope): Envelope => throw new AMQPConnectionBlockedException()];
    }

    /** @param \Closure(Envelope): Envelope $failure */
    #[DataProvider('brokerFailures')]
    public function testKeepsTheOrderWhileTheBrokerFails(\Closure $failure): void
    {
        $broker = new class($failure) implements TransportInterface {
            /** @var list<Envelope> */
            public array $sent = [];

            /** @param (\Closure(Envelope): Envelope)|null $failure */
            public function __construct(public ?\Closure $failure)
            {
            }

            public function send(Envelope $envelope): Envelope
            {
                if (null !== $this->failure) {
                    return ($this->failure)($envelope);
                }

                return $this->sent[] = $envelope;
            }

            public function get(): iterable
            {
                return [];
            }

            public function ack(Envelope $envelope): void
            {
            }

            public function reject(Envelope $envelope): void
            {
            }
        };
        static::getContainer()->set('messenger.transport.inventory', $broker);
        $shop = $this->openShop();

        $this->api('POST', "/$shop/orders", ['quantity' => 1], 202);

        $waiting = fn (): int => (int) $this->databases()->of(Service::Ordering)->fetchOne('SELECT COUNT(*) FROM outbox');
        self::assertSame(1, $waiting());
        self::assertSame(0, (int) $this->databases()->lab()->fetchOne('SELECT COUNT(*) FROM deliveries WHERE shop_id = ?', [$shop]));

        $broker->failure = null;

        self::assertSame(1, $this->service(Outbox::class)->sweep(Service::Ordering, 0));
        self::assertSame(0, $waiting());
        self::assertCount(1, $broker->sent);
        self::assertSame(1, (int) $this->databases()->lab()->fetchOne('SELECT COUNT(*) FROM deliveries WHERE shop_id = ?', [$shop]));
    }
}
