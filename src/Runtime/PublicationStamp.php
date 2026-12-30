<?php

declare(strict_types=1);

namespace App\Runtime;

use Symfony\Component\Messenger\Stamp\StampInterface;

final readonly class PublicationStamp implements StampInterface
{
    public function __construct(public Service $sender, public ?int $delayMs)
    {
    }
}
