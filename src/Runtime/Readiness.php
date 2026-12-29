<?php

declare(strict_types=1);

namespace App\Runtime;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class Readiness
{
    private const int MAX_SILENCE = 60;
    private const int CLOCK_TOLERANCE = 5;

    /**
     * @param list<string> $workers
     * @param string       $startFile touched each time the web server starts
     */
    public function __construct(
        private Heartbeats $heartbeats,
        private Broker $broker,
        #[Autowire('%shop.workers%')] private array $workers,
        #[Autowire('%shop.start_file%')] private string $startFile,
    ) {
    }

    /** @return array{status: string, failed: list<string>} */
    public function report(): array
    {
        $now = time();
        $oldest = $now - self::MAX_SILENCE;
        $newest = $now + self::CLOCK_TOLERANCE;
        $startedAt = (int) @filemtime($this->startFile);
        $failed = [];
        if (0 === $startedAt || $startedAt > $newest) {
            $startedAt = 0;
            $failed[] = 'web';
        }
        foreach ($this->workers as $worker) {
            $last = $this->heartbeats->last($worker);
            if ($last <= $startedAt || $last < $oldest || $last > $newest) {
                $failed[] = $worker;
            }
        }
        if (!$this->broker->isReachable()) {
            $failed[] = 'rabbitmq';
        }

        return [
            'status' => match (true) {
                [] === $failed => 'ok',
                $startedAt > $oldest => 'starting',
                default => 'unavailable',
            },
            'failed' => $failed,
        ];
    }
}
