<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Tests\ShopTestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class ShopControllerTest extends ShopTestCase
{
    public function testUnknownShop(): void
    {
        $path = '/00000000-0000-4000-8000-000000000000';
        $expected = ['error' => 'shop_not_found'];
        self::assertSame($expected, $this->api('GET', $path, status: 404));
        self::assertSame($expected, $this->api('POST', $path.'/orders', ['quantity' => 1], 404));
        self::assertSame($expected, $this->api('PUT', $path.'/faults', [], 404));
    }

    #[TestWith([0])]
    #[TestWith([4])]
    #[TestWith(['1'])]
    #[TestWith([null])]
    public function testInvalidQuantity(mixed $quantity): void
    {
        self::assertSame(['error' => 'invalid_input'], $this->api('POST', '/'.$this->openShop().'/orders', ['quantity' => $quantity], 422));
    }

    public function testSavesFaultsAndShowsAnOpenOrder(): void
    {
        $shop = $this->openShop();
        $faults = [
            'down' => ['inventory' => false, 'payment' => true, 'shipping' => false],
            'bankTimeout' => true, 'duplicates' => true, 'slow' => true, 'deduplication' => false, 'atomicStock' => false,
            'breaker' => false, 'admission' => true, 'parking' => true, 'consumers' => 3,
        ];
        self::assertSame($faults, $this->api('PUT', "/$shop/faults", $faults));
        $this->api('POST', "/$shop/orders", ['quantity' => 1], 202);

        $snapshot = $this->api('GET', "/$shop");
        self::assertSame($faults, $snapshot['faults']);
        self::assertSame('placed', $snapshot['orders'][0]['status']);
        self::assertFalse($snapshot['settled']);
    }

    public function testInvalidFaults(): void
    {
        $shop = $this->openShop();
        self::assertSame(['error' => 'invalid_input'], $this->api('PUT', "/$shop/faults", ['down' => []], 422));
        self::assertSame(['error' => 'invalid_input'], $this->api('PUT', "/$shop/faults", ['duplicates' => true], 422));
        $faults = $this->api('GET', "/$shop")['faults'];
        self::assertSame(['error' => 'invalid_input'], $this->api('PUT', "/$shop/faults", ['consumers' => 2] + $faults, 422));
        self::assertSame(['error' => 'invalid_input'], $this->api('PUT', "/$shop/faults", ['breaker' => 1] + $faults, 422));
        $this->api('PUT', "/$shop/faults", $faults);
    }

    #[TestWith([0])]
    #[TestWith([21])]
    #[TestWith([null])]
    public function testInvalidStock(?int $stock): void
    {
        self::assertSame(['error' => 'invalid_input'], $this->api('POST', '', ['stock' => $stock], 422));
    }

    public function testLimitsNewShops(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            $this->openShop();
        }
        self::assertSame(['error' => 'too_many_requests'], $this->api('POST', '', status: 429));
        self::assertGreaterThan(0, (int) $this->client->getResponse()->headers->get('Retry-After'));
    }

    public function testLimitsOrders(): void
    {
        $shop = $this->openShop();
        for ($i = 0; $i < 30; ++$i) {
            $this->api('POST', "/$shop/orders", ['quantity' => 1], 202);
        }
        self::assertSame(['error' => 'too_many_requests'], $this->api('POST', "/$shop/orders", ['quantity' => 1], 429));
        self::assertSame(['error' => 'too_many_requests'], $this->api('PUT', "/$shop/faults", ['down' => ['inventory' => false, 'payment' => false, 'shipping' => false], 'duplicates' => false, 'slow' => false, 'deduplication' => true], 429));
    }

    public function testLimitsReadsForEachVisitor(): void
    {
        $shop = $this->openShop();
        for ($i = 0; $i < 30; ++$i) {
            $this->api('GET', "/$shop");
        }

        self::assertSame(['error' => 'too_many_requests'], $this->api('GET', "/$shop", status: 429));
        self::assertGreaterThan(0, (int) $this->client->getResponse()->headers->get('Retry-After'));
        $this->api('GET', "/$shop/orders/00000000-0000-4000-8000-000000000000", status: 429);
        $this->client->setServerParameter('REMOTE_ADDR', '198.51.100.7');
        $this->api('GET', "/$shop");
    }

    #[TestWith(['127.0.0.1', 201])]
    #[TestWith(['192.0.2.1', 429])]
    public function testBelievesAForwardedAddressOnlyFromATrustedProxy(string $proxy, int $secondVisitor): void
    {
        $_SERVER['TRUSTED_PROXIES'] = $_ENV['TRUSTED_PROXIES'] = $proxy;
        try {
            self::ensureKernelShutdown();
            $this->client = self::createClient();
            $this->client->disableReboot();
            for ($i = 0; $i < 5; ++$i) {
                $this->client->request('POST', '/api/shops', server: ['HTTP_X_FORWARDED_FOR' => '203.0.113.1']);
                self::assertResponseStatusCodeSame(201);
            }

            $this->client->request('POST', '/api/shops', server: ['HTTP_X_FORWARDED_FOR' => '203.0.113.2']);
            self::assertResponseStatusCodeSame($secondVisitor);
        } finally {
            unset($_SERVER['TRUSTED_PROXIES'], $_ENV['TRUSTED_PROXIES']);
        }
    }

    #[TestWith(['private_ranges', 429])]
    #[TestWith(['private_ranges,173.245.48.0/20', 201])]
    public function testSeesTheVisitorBehindACdnOnlyWhenItsRangeIsTrusted(string $proxies, int $secondVisitor): void
    {
        $_SERVER['TRUSTED_PROXIES'] = $_ENV['TRUSTED_PROXIES'] = $proxies;
        try {
            self::ensureKernelShutdown();
            $this->client = self::createClient();
            $this->client->disableReboot();
            $this->client->setServerParameter('REMOTE_ADDR', '172.18.0.1');
            for ($i = 0; $i < 5; ++$i) {
                $this->client->request('POST', '/api/shops', server: ['HTTP_X_FORWARDED_FOR' => '203.0.113.1, 173.245.48.5']);
                self::assertResponseStatusCodeSame(201);
            }

            $this->client->request('POST', '/api/shops', server: ['HTTP_X_FORWARDED_FOR' => '203.0.113.2, 173.245.48.5']);
            self::assertResponseStatusCodeSame($secondVisitor);
        } finally {
            unset($_SERVER['TRUSTED_PROXIES'], $_ENV['TRUSTED_PROXIES']);
        }
    }
}
