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
}
