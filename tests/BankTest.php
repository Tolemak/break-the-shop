<?php

declare(strict_types=1);

namespace App\Tests;

use App\Payment\Bank;
use App\Runtime\Databases;
use App\Runtime\Service;
use App\Runtime\StepRefused;

final class BankTest extends ShopTestCase
{
    /** @var list<int> */
    private array $pauses = [];

    public function testAllWorkersShareTheWaitsOfOneShop(): void
    {
        $banks = [$this->bank(), $this->bank()];
        for ($call = 0; $call < 30; ++$call) {
            $this->hang($banks[$call % 2], 'one');
        }
        self::assertSame(array_fill(0, 20, 400_000), $this->pauses);

        $this->hang($banks[0], 'two');
        self::assertCount(21, $this->pauses);
    }

    public function testAWaitCountsForTenMinutes(): void
    {
        $bank = $this->bank();
        for ($call = 0; $call < 21; ++$call) {
            $this->hang($bank, 'one');
        }
        self::assertCount(20, $this->pauses);

        $age = 'UPDATE bank_waits SET started_at = started_at - CAST(? AS INTEGER)';
        $this->databases()->of(Service::Payment)->executeStatement($age, [540_000]);
        $this->hang($bank, 'one');
        self::assertCount(20, $this->pauses);

        $this->databases()->of(Service::Payment)->executeStatement($age, [60_000]);
        $this->hang($bank, 'one');
        self::assertCount(21, $this->pauses);
    }

    public function testTheWaitsAreRemovedWithTheShop(): void
    {
        $this->hang($this->bank(), 'one');
        $this->hang($this->bank(), 'two');
        $this->databases()->forget('one');

        self::assertSame(['two'], $this->databases()->of(Service::Payment)->fetchFirstColumn('SELECT shop_id FROM bank_waits'));
    }

    public function testAHealthyBankOnlyTakesItsTimeToAnswer(): void
    {
        $this->bank()->call('one', false);

        self::assertSame([250_000], $this->pauses);
    }

    /** Has its own connection, like a worker in its own container */
    private function bank(): Bank
    {
        $directory = static::getContainer()->getParameter('shop.data_dir');
        self::assertIsString($directory);

        return new Bank(250, 400, new Databases($directory), function (int $microseconds): void {
            $this->pauses[] = $microseconds;
        });
    }

    private function hang(Bank $bank, string $shop): void
    {
        try {
            $bank->call($shop, true);
        } catch (StepRefused) {
            return;
        }
        self::fail('A hanging bank answered');
    }
}
