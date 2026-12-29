<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Runtime\Broker;
use App\Runtime\Heartbeats;
use App\Tests\ShopTestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class ReadyControllerTest extends ShopTestCase
{
    public function testAnIdleWorkerReportsThatItIsAlive(): void
    {
        self::assertSame(0, $this->service(Heartbeats::class)->last('worker'));
        $this->work();

        self::assertGreaterThanOrEqual(time() - 5, $this->service(Heartbeats::class)->last('worker'));
    }

    /** @param list<string> $silent */
    #[TestWith([[], true, 200, '{"status":"ok","failed":[]}'])]
    #[TestWith([['payment'], true, 503, '{"status":"unavailable","failed":["payment"]}'])]
    #[TestWith([['ordering', 'pool-2'], false, 503, '{"status":"unavailable","failed":["ordering","pool-2","rabbitmq"]}'])]
    public function testReportsWhatDoesNotWork(array $silent, bool $broker, int $status, string $body): void
    {
        $this->brokerAnswers($broker);
        $directory = static::getContainer()->getParameter('shop.data_dir');
        self::assertIsString($directory);
        foreach (array_diff(['ordering', 'inventory', 'payment', 'shipping', 'pool-1', 'pool-2'], $silent) as $worker) {
            new Heartbeats($directory, $worker)->beat();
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

    private function brokerAnswers(bool $reachable): void
    {
        static::getContainer()->set(Broker::class, new Broker('', static fn (): bool => $reachable));
    }
}
