<?php

declare(strict_types=1);

namespace App\Shipping;

use App\Messages\CreateShipment;
use App\Messages\ShipmentCreated;
use App\Runtime\MessageRunner;
use App\Runtime\Outcome;
use App\Runtime\Service;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class ShippingHandler
{
    public function __construct(private MessageRunner $runner)
    {
    }

    #[AsMessageHandler]
    public function create(CreateShipment $command): void
    {
        $this->runner->run(Service::Shipping, $command, static function (Connection $database) use ($command): Outcome {
            $database->insert('shipments', ['shop_id' => $command->shopId, 'order_id' => $command->orderId]);

            return Outcome::changed(ShipmentCreated::after($command));
        });
    }
}
