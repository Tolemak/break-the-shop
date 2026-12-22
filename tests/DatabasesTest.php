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
        for ($round = 0; $round < 3; ++$round) {
            $directory = sys_get_temp_dir().'/shop-'.bin2hex(random_bytes(6));
            $code = \sprintf(
                'require %s; $databases = new %s(%s); time_sleep_until(%F); $databases->lab(); foreach (%s::cases() as $service) { $databases->of($service); }',
                var_export(\dirname(__DIR__).'/vendor/autoload.php', true),
                '\\'.Databases::class,
                var_export($directory, true),
                microtime(true) + 1.5,
                '\\'.Service::class,
            );
            $processes = [];
            for ($i = 0; $i < 12; ++$i) {
                $process = proc_open([\PHP_BINARY, '-r', $code], [1 => ['file', $directory.'-'.$i, 'w'], 2 => ['file', $directory.'-'.$i, 'a']], $pipes);
                self::assertIsResource($process);
                $processes[] = $process;
            }
            $failures = '';
            foreach ($processes as $i => $process) {
                proc_close($process);
                $failures .= file_get_contents($directory.'-'.$i);
                unlink($directory.'-'.$i);
            }
            array_map(unlink(...), glob($directory.'/*') ?: []);
            rmdir($directory);
            self::assertSame('', $failures);
        }
    }
}
