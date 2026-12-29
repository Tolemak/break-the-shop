<?php

declare(strict_types=1);

namespace App\Runtime;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class Readiness
{
    private const int MAX_SILENCE = 60;

    /**
     * @param list<string> $workers
     * @param string       $startFile written by the web server when it starts, empty when there is none
     */
    public function __construct(
        private Heartbeats $heartbeats,
        private Broker $broker,
        #[Autowire('%shop.workers%')] private array $workers,
        #[Autowire('%env(APACHE_PID_FILE)%')] private string $startFile,
    ) {
    }

    /** @return array{status: string, failed: list<string>} */
    public function report(): array
    {
        $startedAt = '' === $this->startFile ? 0 : (int) @filemtime($this->startFile);
        $oldest = time() - self::MAX_SILENCE;
        $failed = [];
        foreach ($this->workers as $worker) {
            if ($this->heartbeats->last($worker) < max($oldest, $startedAt)) {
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
