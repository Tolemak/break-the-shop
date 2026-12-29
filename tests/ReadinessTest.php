<?php

declare(strict_types=1);

namespace App\Tests;

use App\Runtime\Broker;
use App\Runtime\Heartbeats;
use App\Runtime\Readiness;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class ReadinessTest extends TestCase
{
    private const array WORKERS = ['payment', 'pool-1'];

    private string $directory;
    private int $now;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/ready-'.bin2hex(random_bytes(6));
        $this->now = time();
    }

    protected function tearDown(): void
    {
        foreach (['payment.alive', 'pool-1.alive', 'web.started'] as $file) {
            if (is_file($this->directory.'/'.$file)) {
                unlink($this->directory.'/'.$file);
            }
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    public function testIsReadyWhenEveryWorkerReportedInTheLastMinute(): void
    {
        $this->beat('payment', 5);
        $this->beat('pool-1', 55);

        self::assertSame(['status' => 'ok', 'failed' => []], $this->report());
    }

    public function testNamesAWorkerThatNeverReported(): void
    {
        $this->beat('payment', 5);

        self::assertSame(['status' => 'unavailable', 'failed' => ['pool-1']], $this->report());
    }

    public function testNamesAWorkerThatWentSilentMoreThanAMinuteAgo(): void
    {
        $this->beat('payment', 65);
        $this->beat('pool-1', 5);

        self::assertSame(['status' => 'unavailable', 'failed' => ['payment']], $this->report());
    }

    public function testNamesABrokerThatCannotBeReached(): void
    {
        $this->beat('payment', 5);
        $this->beat('pool-1', 5);

        self::assertSame(['status' => 'unavailable', 'failed' => ['rabbitmq']], $this->report(broker: false));
    }

    /** @param list<string> $failed */
    #[TestWith([20, 'starting', ['payment']])]
    #[TestWith([10, 'starting', ['payment']])]
    #[TestWith([9, 'ok', []])]
    public function testOnlyAReportLaterThanTheStartCounts(int $paymentAge, string $status, array $failed): void
    {
        $this->beat('payment', $paymentAge);
        $this->beat('pool-1', 5);

        self::assertSame(['status' => $status, 'failed' => $failed], $this->report(startedAgo: 10));
    }

    /** @param list<string> $failed */
    #[TestWith([3, 'ok', []])]
    #[TestWith([30, 'unavailable', ['payment']])]
    public function testAReportFromTheFutureIsNotASignOfLife(int $secondsAhead, string $status, array $failed): void
    {
        $this->beat('payment', -$secondsAhead);
        $this->beat('pool-1', 5);

        self::assertSame(['status' => $status, 'failed' => $failed], $this->report());
    }

    #[TestWith([null])]
    #[TestWith([-30])]
    public function testIsNotReadyWithoutAValidStartMarker(?int $startedAgo): void
    {
        $this->beat('payment', 5);
        $this->beat('pool-1', 5);

        self::assertSame(['status' => 'unavailable', 'failed' => ['web']], $this->report(startedAgo: $startedAgo));
    }

    /** @param list<string> $failed */
    #[TestWith([5, 'starting', self::WORKERS])]
    #[TestWith([-4, 'ok', []])]
    public function testToleratesAStartMarkerThreeSecondsAhead(int $workerAge, string $status, array $failed): void
    {
        $this->beat('payment', $workerAge);
        $this->beat('pool-1', $workerAge);

        self::assertSame(['status' => $status, 'failed' => $failed], $this->report(startedAgo: -3));
    }

    public function testAWorkerStillSilentAMinuteAfterTheStartIsAFailure(): void
    {
        $this->beat('payment', 5);

        self::assertSame(['status' => 'unavailable', 'failed' => ['pool-1']], $this->report(startedAgo: 65));
    }

    public function testNothingAnswersOnAClosedPort(): void
    {
        self::assertFalse(new Broker('phpamqplib://guest:guest@127.0.0.1:1/%2f/shop')->isReachable());
    }

    public function testEveryWorkerOfTheComposeStackIsExpected(): void
    {
        $root = \dirname(__DIR__);
        $names = [];
        foreach (Yaml::parseFile($root.'/compose.yaml')['services'] as $service) {
            if (isset($service['environment']['WORKER_NAME'])) {
                $names[] = $service['environment']['WORKER_NAME'];
            }
        }

        self::assertSame($names, Yaml::parseFile($root.'/config/services.yaml')['parameters']['shop.workers']);
    }

    private function beat(string $worker, int $secondsAgo): void
    {
        new Heartbeats($this->directory, $worker)->beat();
        touch($this->directory.'/'.$worker.'.alive', $this->now - $secondsAgo);
    }

    /** @return array{status: string, failed: list<string>} */
    private function report(bool $broker = true, ?int $startedAgo = 600): array
    {
        $startFile = $this->directory.'/web.started';
        if (null !== $startedAgo) {
            touch($startFile, $this->now - $startedAgo);
        }

        return new Readiness(
            new Heartbeats($this->directory, 'web'),
            new Broker('', static fn (): bool => $broker),
            self::WORKERS,
            $startFile,
        )->report();
    }
}
