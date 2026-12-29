<?php

declare(strict_types=1);

namespace App\Runtime;

use Jwage\PhpAmqpLibMessengerBundle\Transport\AmqpConnectionFactory;
use Jwage\PhpAmqpLibMessengerBundle\Transport\DsnParser;
use PhpAmqpLib\Exception\AMQPExceptionInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class Broker
{
    private const float TIMEOUT_SECONDS = 2.0;

    /** @param (\Closure(): bool)|null $connect logs in to the broker by default */
    public function __construct(#[Autowire('%env(MESSENGER_DSN)%')] #[\SensitiveParameter] private string $dsn, private ?\Closure $connect = null)
    {
    }

    public function isReachable(): bool
    {
        return ($this->connect ?? $this->logIn(...))();
    }

    private function logIn(): bool
    {
        $config = new DsnParser()->parseDsn($this->dsn, [
            'connect_timeout' => self::TIMEOUT_SECONDS,
            'read_timeout' => self::TIMEOUT_SECONDS,
            'write_timeout' => self::TIMEOUT_SECONDS,
            'rpc_timeout' => self::TIMEOUT_SECONDS,
        ]);
        try {
            $connection = new AmqpConnectionFactory()->create($config);
            $connection->channel();
            $connection->close();
        } catch (AMQPExceptionInterface) {
            return false;
        }

        return true;
    }
}
