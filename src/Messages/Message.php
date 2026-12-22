<?php

declare(strict_types=1);

namespace App\Messages;

use App\Runtime\Service;
use Symfony\Component\Uid\Uuid;

/** @phpstan-consistent-constructor */
abstract readonly class Message
{
    public function __construct(
        public string $messageId,
        public string $shopId,
        public string $orderId,
        public int $orderNumber,
        public int $quantity,
        public int $amountCents,
        public ?string $causationId = null,
    ) {
    }

    public static function about(string $shopId, string $orderId, int $orderNumber, int $quantity, int $amountCents, ?string $causationId = null): static
    {
        return new static(Uuid::v7()->toRfc4122(), $shopId, $orderId, $orderNumber, $quantity, $amountCents, $causationId);
    }

    public static function after(self $cause): static
    {
        return static::about($cause->shopId, $cause->orderId, $cause->orderNumber, $cause->quantity, $cause->amountCents, $cause->messageId);
    }

    public static function decode(string $class, string $body): self
    {
        $fields = json_decode($body, true, flags: \JSON_THROW_ON_ERROR);
        if (!is_subclass_of($class, self::class) || !\is_array($fields)) {
            throw new \UnexpectedValueException('This is not a stored message');
        }

        return new $class(...$fields);
    }

    public function encode(): string
    {
        return json_encode(get_object_vars($this), \JSON_THROW_ON_ERROR);
    }

    public static function recipient(): Service
    {
        return Service::Ordering;
    }

    public static function name(): string
    {
        return substr(strrchr(static::class, '\\') ?: static::class, 1);
    }
}
