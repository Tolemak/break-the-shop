<?php

declare(strict_types=1);

namespace App\Runtime;

use App\Messages\Message;

final readonly class Outcome
{
    /** @param list<Message> $messages */
    private function __construct(public bool $changed, public array $messages)
    {
    }

    public static function changed(Message ...$messages): self
    {
        return new self(true, array_values($messages));
    }

    public static function unchanged(Message ...$messages): self
    {
        return new self(false, array_values($messages));
    }
}
