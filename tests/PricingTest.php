<?php

use Illuminate\Database\Capsule\Manager as Capsule;

final class PricingTest extends TestCase
{
    private function serverTypes(): array
    {
        $price = fn ($loc, $net, $gross) => ['location' => $loc, 'price_monthly' => ['net' => $net, 'gross' => $gross]];

        return [200, ['server_types' => [
            ['id' => 1, 'name' => 'cx22', 'prices' => [$price('fsn1', '3.50', '4.17'), $price('ash', '5.00', '5.95')]],
            ['id' => 2, 'name' => 'cpx11', 'prices' => [$price('ash', '6.00', '7.14')]],
        ], 'meta' => ['pagination' => ['next_page' => null]]]];
    }

    public function testNetPriceAndCheapestLocation(): void
    {
        $this->api->on('GET server_types', $this->serverTypes());

        $types = hetznercloud_ServerTypes($this->params);

        $this->assertSame('cx22', $types[0]['name']);
        $this->assertSame(3.5, $types[0]['price']);
        $this->assertSame(['fsn1' => 3.5, 'ash' => 5.0], $types[0]['prices']);
    }

    public function testLocationFiltersAndPrices(): void
    {
        $this->api->on('GET server_types', $this->serverTypes());

        $types = hetznercloud_ServerTypes($this->params, 'ash');

        $this->assertSame(['cx22', 'cpx11'], array_column($types, 'name'));
        $this->assertSame(5.0, $types[0]['price']);
        $this->assertSame(['cx22'], array_column(hetznercloud_ServerTypes($this->params, 'fsn1'), 'name'));
    }

    public function testFloatingIpCostUsesNetPerLocation(): void
    {
        $this->api->on('GET pricing', [200, ['pricing' => ['floating_ips' => [['type' => 'ipv4', 'prices' => [
            ['location' => 'fsn1', 'price_monthly' => ['net' => '3.00', 'gross' => '3.57']],
            ['location' => 'ash', 'price_monthly' => ['net' => '4.00', 'gross' => '4.76']],
        ]]]]]]);

        $this->assertSame(4.0, hetznercloud_FloatingIpCost($this->params, 'ash'));
        $this->assertSame(3.0, hetznercloud_FloatingIpCost($this->params));
    }

    public function testConvertEurUsesCurrencyRates(): void
    {
        // Default currency is USD at rate 1; EUR is worth 0.5 of it per WHMCS convention (1 USD = 0.5 EUR).
        Capsule::table('tblcurrencies')->delete();
        Capsule::table('tblcurrencies')->insert([
            ['id' => 1, 'code' => 'USD', 'rate' => 1, 'default' => 1],
            ['id' => 2, 'code' => 'EUR', 'rate' => 0.5, 'default' => 0],
            ['id' => 3, 'code' => 'GBP', 'rate' => 0.4, 'default' => 0],
        ]);

        $this->assertSame([1 => 20.0, 2 => 10.0, 3 => 8.0], hetznercloud_ConvertEur(10.0));
    }

    public function testConvertEurWhenEurIsDefault(): void
    {
        Capsule::table('tblcurrencies')->insert(['id' => 2, 'code' => 'USD', 'rate' => 1.1, 'default' => 0]);

        $this->assertSame([1 => 10.0, 2 => 11.0], hetznercloud_ConvertEur(10.0));
    }

    public function testManualEurRateWhenNoEurCurrency(): void
    {
        Capsule::table('tblcurrencies')->delete();
        Capsule::table('tblcurrencies')->insert([
            ['id' => 1, 'code' => 'USD', 'rate' => 1, 'default' => 1],
            ['id' => 2, 'code' => 'GBP', 'rate' => 0.8, 'default' => 0],
        ]);
        hetznercloud_SetSetting('eur_rate', '1.1');

        $this->assertSame([1 => 11.0, 2 => 8.8], hetznercloud_ConvertEur(10.0));
    }

    public function testVatIsAddedToCost(): void
    {
        Capsule::table('tblcurrencies')->delete();
        Capsule::table('tblcurrencies')->insert(['id' => 1, 'code' => 'EUR', 'rate' => 1, 'default' => 1]);
        hetznercloud_SetSetting('vat_pct', '19');

        $this->assertSame([1 => 11.9], hetznercloud_ConvertEur(10.0));
    }
}
