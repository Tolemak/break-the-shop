<?php

declare(strict_types=1);

namespace App\Runtime;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class Heartbeats
{
    public function __construct(
        #[Autowire('%shop.data_dir%')] private string $directory,
        #[Autowire('%env(WORKER_NAME)%')] private string $worker,
    ) {
    }

    public function beat(): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o770, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Cannot create the data directory');
        }
        touch($this->file($this->worker));
    }

    /** @return int Unix time of the last beat, 0 when there was none */
    public function last(string $worker): int
    {
        clearstatcache(true, $this->file($worker));

        return (int) @filemtime($this->file($worker));
    }

    private function file(string $worker): string
    {
        return $this->directory.'/'.$worker.'.alive';
    }
}
