<?php

declare(strict_types=1);

namespace App\Runtime;

final class StepRefused extends \RuntimeException
{
    public function __construct(public readonly DeliveryError $error)
    {
        parent::__construct($error->value);
    }
}
