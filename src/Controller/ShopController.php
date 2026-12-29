<?php

declare(strict_types=1);

namespace App\Controller;

use App\Lab\Faults;
use App\Lab\Shop;
use App\Lab\Shops;
use App\Lab\SnapshotReader;
use App\Ordering\Bursts;
use App\Ordering\KeyReused;
use App\Ordering\Orders;
use App\Runtime\Parking;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

#[Route('/api/shops')]
final readonly class ShopController
{
    private const int MAX_QUANTITY = 3;
    private const int MAX_BURST = 10;
    private const string KEY_FORMAT = '/^[A-Za-z0-9_-]{16,64}$/D';

    public function __construct(
        private Shops $shops,
        private SnapshotReader $snapshots,
        private Orders $orders,
        private Bursts $bursts,
        private Parking $parking,
        private RateLimiterFactoryInterface $shopLimiter,
        private RateLimiterFactoryInterface $actionLimiter,
        private RateLimiterFactoryInterface $readLimiter,
    ) {
    }

    #[Route('', methods: ['POST'])]
    public function open(Request $request): JsonResponse
    {
        $stock = '' === $request->getContent() ? Shops::MAX_STOCK : self::number($this->input($request), 'stock', 1, Shops::MAX_STOCK);
        if (null === $stock) {
            return $this->error('invalid_input', 422);
        }

        return $this->limit($this->shopLimiter, $request->getClientIp() ?? 'unknown')
            ?? $this->answer($this->snapshots->read($this->shops->open($stock), 0), 201);
    }

    #[Route('/{id}', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function show(string $id, Request $request): JsonResponse
    {
        return $this->read($id, $request, fn (Shop $shop): JsonResponse => $this->answer($this->snapshots->read($shop, max(0, (int) $request->query->getString('after', '0')))));
    }

    #[Route('/{id}/orders', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function order(string $id, Request $request): JsonResponse
    {
        return $this->act($id, $request, function (Shop $shop, array $input) use ($request): JsonResponse {
            $quantity = self::number($input, 'quantity', 1, self::MAX_QUANTITY);
            if (null === $quantity) {
                return $this->error('invalid_input', 422);
            }
            $key = $request->headers->get('Idempotency-Key');
            if (null !== $key && 1 !== preg_match(self::KEY_FORMAT, $key)) {
                return $this->error('invalid_idempotency_key', 422);
            }
            try {
                $orderId = null === $key ? ($this->orders->place($shop, $quantity)[0] ?? null)?->id : $this->orders->placeOnce($shop, $quantity, $key);
            } catch (KeyReused) {
                return $this->error('idempotency_key_reused', 422);
            }

            return null === $orderId ? $this->refused($shop) : $this->answer(['orderId' => $orderId], 202);
        });
    }

    #[Route('/{id}/bursts', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function burst(string $id, Request $request): JsonResponse
    {
        return $this->act($id, $request, function (Shop $shop, array $input): JsonResponse {
            $size = self::number($input, 'size', 2, self::MAX_BURST);
            $quantity = self::number($input, 'quantity', 1, self::MAX_QUANTITY);
            if (null === $size || null === $quantity) {
                return $this->error('invalid_input', 422);
            }
            $burst = $this->bursts->run($shop, $size, $quantity);

            return null === $burst ? $this->error('order_limit', 429) : $this->answer($burst, 202);
        });
    }

    #[Route('/{id}/faults', requirements: ['id' => Requirement::UUID], methods: ['PUT'])]
    public function faults(string $id, Request $request): JsonResponse
    {
        return $this->act($id, $request, function (Shop $shop, array $input): JsonResponse {
            $faults = Faults::fromInput($input);
            if (null === $faults) {
                return $this->error('invalid_input', 422);
            }
            $this->shops->setFaults($shop->id, $faults);

            return $this->answer($faults);
        });
    }

    #[Route('/{id}/orders/{orderId}', requirements: ['id' => Requirement::UUID, 'orderId' => Requirement::UUID], methods: ['GET'])]
    public function trace(string $id, string $orderId, Request $request): JsonResponse
    {
        return $this->read($id, $request, function (Shop $shop) use ($orderId): JsonResponse {
            $trace = $this->snapshots->trace($shop, $orderId);

            return null === $trace ? $this->error('order_not_found', 404) : $this->answer($trace);
        });
    }

    #[Route('/{id}/parked/{messageId}', requirements: ['id' => Requirement::UUID, 'messageId' => Requirement::UUID], methods: ['POST'])]
    public function parked(string $id, string $messageId, Request $request): JsonResponse
    {
        return $this->act($id, $request, function (Shop $shop, array $input) use ($messageId): JsonResponse {
            $done = match ($input['action'] ?? null) {
                'retry' => $this->parking->retry($shop->id, $messageId),
                'discard' => $this->parking->discard($shop->id, $messageId),
                default => null,
            };

            return match ($done) {
                null => $this->error('invalid_input', 422),
                false => $this->error('message_not_found', 404),
                true => $this->answer(['messageId' => $messageId], 202),
            };
        });
    }

    /** @param \Closure(Shop): JsonResponse $answer */
    private function read(string $id, Request $request, \Closure $answer): JsonResponse
    {
        $limited = $this->limit($this->readLimiter, $request->getClientIp() ?? 'unknown');
        if (null !== $limited) {
            return $limited;
        }
        $shop = $this->shops->find($id);

        return null === $shop ? $this->error('shop_not_found', 404) : $answer($shop);
    }

    /** @param \Closure(Shop, array<mixed>): JsonResponse $action */
    private function act(string $id, Request $request, \Closure $action): JsonResponse
    {
        $shop = $this->shops->find($id);
        if (null === $shop) {
            return $this->error('shop_not_found', 404);
        }

        return $this->limit($this->actionLimiter, $id) ?? $action($shop, $this->input($request));
    }

    /** @return array<mixed> */
    private function input(Request $request): array
    {
        $input = json_decode($request->getContent(), true);

        return \is_array($input) ? $input : [];
    }

    /** @param array<mixed> $input */
    private static function number(array $input, string $name, int $min, int $max): ?int
    {
        $value = $input[$name] ?? null;

        return \is_int($value) && $value >= $min && $value <= $max ? $value : null;
    }

    private function refused(Shop $shop): JsonResponse
    {
        return $this->orders->isFull($shop) ? $this->error('order_limit', 429) : $this->tooMany(1, 'shop_busy');
    }

    private function limit(RateLimiterFactoryInterface $factory, string $key): ?JsonResponse
    {
        $limit = $factory->create($key)->consume();

        return $limit->isAccepted() ? null : $this->tooMany(max(1, $limit->getRetryAfter()->getTimestamp() - time()));
    }

    private function tooMany(int $seconds, string $code = 'too_many_requests'): JsonResponse
    {
        $response = $this->error($code, 429);
        $response->headers->set('Retry-After', (string) $seconds);

        return $response;
    }

    private function error(string $code, int $status): JsonResponse
    {
        return $this->answer(['error' => $code], $status);
    }

    private function answer(mixed $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store']);
    }
}
