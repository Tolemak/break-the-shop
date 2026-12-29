<?php

declare(strict_types=1);

namespace App\Controller;

use App\Runtime\Readiness;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
final readonly class ReadyController
{
    public function __construct(private Readiness $readiness, private RateLimiterFactoryInterface $readLimiter)
    {
    }

    #[Route('/ready', name: 'ready', methods: ['GET'])]
    public function __invoke(Request $request): JsonResponse
    {
        $limit = $this->readLimiter->create($request->getClientIp() ?? 'unknown')->consume();
        if (!$limit->isAccepted()) {
            return new JsonResponse(['error' => 'too_many_requests'], 429, [
                'Cache-Control' => 'no-store',
                'Retry-After' => (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()),
            ]);
        }
        $report = $this->readiness->report();

        return new JsonResponse($report, [] === $report['failed'] ? 200 : 503, ['Cache-Control' => 'no-store']);
    }
}
