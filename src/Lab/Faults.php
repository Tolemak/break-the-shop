<?php

declare(strict_types=1);

namespace App\Lab;

use App\Runtime\Service;

final readonly class Faults implements \JsonSerializable
{
    public const int POOL = 3;
    private const array SWITCHES = ['bankTimeout', 'duplicates', 'slow', 'crash', 'deduplication', 'atomicStock', 'breaker', 'admission', 'parking', 'outbox'];

    /** @var array<string, bool> switches that shops and pages from before them do not send */
    private const array ADDED_LATER = ['crash' => false, 'outbox' => true];

    /** @param array{inventory: bool, payment: bool, shipping: bool} $down */
    public function __construct(
        public array $down = ['inventory' => false, 'payment' => false, 'shipping' => false],
        public bool $bankTimeout = false,
        public bool $duplicates = false,
        public bool $slow = false,
        public bool $crash = false,
        public bool $deduplication = true,
        public bool $atomicStock = true,
        public bool $breaker = true,
        public bool $admission = false,
        public bool $parking = false,
        public bool $outbox = true,
        public int $consumers = 1,
    ) {
    }

    public static function fromInput(mixed $input): ?self
    {
        if (!\is_array($input) || !\is_array($input['down'] ?? null) || !\in_array($input['consumers'] ?? null, [1, self::POOL], true)) {
            return null;
        }
        $down = $input['down'];
        if (!\is_bool($down['inventory'] ?? null) || !\is_bool($down['payment'] ?? null) || !\is_bool($down['shipping'] ?? null)) {
            return null;
        }
        $input += self::ADDED_LATER;
        $switches = [];
        foreach (self::SWITCHES as $name) {
            if (!\is_bool($input[$name] ?? null)) {
                return null;
            }
            $switches[$name] = $input[$name];
        }

        return new self(
            ['inventory' => $down['inventory'], 'payment' => $down['payment'], 'shipping' => $down['shipping']],
            ...$switches,
            consumers: $input['consumers'],
        );
    }

    public function isDown(Service $service): bool
    {
        return $this->down[$service->value] ?? false;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
