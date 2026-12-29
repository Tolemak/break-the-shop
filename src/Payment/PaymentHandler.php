<?php

declare(strict_types=1);

namespace App\Payment;

use App\Lab\Shop;
use App\Messages\ChargePayment;
use App\Messages\PaymentCharged;
use App\Messages\PaymentRefunded;
use App\Messages\RefundPayment;
use App\Runtime\MessageRunner;
use App\Runtime\Outcome;
use App\Runtime\Service;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class PaymentHandler
{
    public function __construct(private MessageRunner $runner, private Ledger $ledger, private Breaker $breaker, private Bank $bank)
    {
    }

    #[AsMessageHandler]
    public function charge(ChargePayment $command): void
    {
        $this->runner->run(Service::Payment, $command, function (Connection $database) use ($command): Outcome {
            $this->ledger->charge($database, $command->shopId, $command->orderId, $command->amountCents);

            return Outcome::changed(PaymentCharged::after($command));
        }, $this->callBank(...));
    }

    #[AsMessageHandler]
    public function refund(RefundPayment $command): void
    {
        $this->runner->run(Service::Payment, $command, fn (Connection $database): Outcome => $this->ledger->refund($database, $command->shopId, $command->orderId)
            ? Outcome::changed(PaymentRefunded::after($command))
            : Outcome::unchanged(PaymentRefunded::after($command)), $this->callBank(...));
    }

    private function callBank(Shop $shop): void
    {
        $this->breaker->guard($shop->id, $shop->faults->breaker, fn () => $this->bank->call($shop->id, $shop->faults->bankTimeout));
    }
}
