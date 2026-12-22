<?php

declare(strict_types=1);

namespace App\Tests;

use App\Runtime\Databases;
use App\Runtime\Service;
use PHPUnit\Framework\TestCase;

final class DatabasesTest extends TestCase
{
    public function testManyProcessesCreateTheSameDatabases(): void
    {
        for ($round = 0; $round < 8; ++$round) {
            $directory = sys_get_temp_dir().'/shop-'.bin2hex(random_bytes(6));
            $code = \sprintf(
                'require %s; $databases = new %s(%s); echo "ready\n"; fgets(STDIN); $databases->lab(); foreach (%s::cases() as $service) { $databases->of($service); } echo "done";',
                var_export(\dirname(__DIR__).'/vendor/autoload.php', true),
                '\\'.Databases::class,
                var_export($directory, true),
                '\\'.Service::class,
            );
            $processes = [];
            for ($i = 0; $i < 12; ++$i) {
                $process = proc_open([\PHP_BINARY, '-d', 'display_errors=1', '-r', $code], [['pipe', 'r'], ['pipe', 'w']], $pipes);
                self::assertIsResource($process);
                $processes[] = [$process, $pipes];
            }
            $ready = array_map(static fn (array $entry): string|false => fgets($entry[1][1]), $processes);
            foreach ($processes as [, $pipes]) {
                fclose($pipes[0]);
            }
            $results = [];
            foreach ($processes as [$process, $pipes]) {
                $results[] = [stream_get_contents($pipes[1]), proc_close($process)];
            }
            array_map(unlink(...), glob($directory.'/*') ?: []);
            rmdir($directory);
            self::assertSame(array_fill(0, 12, "ready\n"), $ready);
            self::assertSame(array_fill(0, 12, ['done', 0]), $results);
        }
    }
}
