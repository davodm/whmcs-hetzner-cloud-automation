<?php

final class AvailabilityTest extends TestCase
{
    private function catalog(): array
    {
        $past = gmdate('c', time() - 86400);
        $loc = fn ($name, $until = null) => ['id' => 1, 'name' => $name, 'deprecation' => $until ? ['unavailable_after' => $until, 'announced' => $until] : null];

        return [200, ['server_types' => [
            ['id' => 1, 'name' => 'cx22', 'locations' => [$loc('fsn1'), $loc('nbg1', $past)], 'prices' => [
                ['location' => 'fsn1', 'price_monthly' => ['net' => '3.5']],
                ['location' => 'nbg1', 'price_monthly' => ['net' => '3.5']],
            ]],
        ], 'meta' => ['pagination' => ['next_page' => null]]]];
    }

    public function testDeprecatedLocationIsExcluded(): void
    {
        $this->api->on('GET server_types', $this->catalog());

        $this->assertTrue(hetznercloud_TypeAvailable($this->params, 'cx22', 'fsn1'));
        $this->assertFalse(hetznercloud_TypeAvailable($this->params, 'cx22', 'nbg1'));
        $this->assertSame([], hetznercloud_ServerTypes($this->params, 'nbg1'));
    }

    public function testProvisionRefusesUnavailableCombination(): void
    {
        $this->api->on('GET server_types', $this->catalog());
        $params = ['configoption3' => 'nbg1', 'auto_setup' => 'off'] + $this->params;

        $result = hetznercloud_Provision($params);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('not available in nbg1', $result['message']);
        $this->assertCount(0, array_filter($this->api->calls, fn ($c) => $c['method'] === 'POST'));
    }

    public function testUnknownCatalogDoesNotBlock(): void
    {
        $this->api->on('GET server_types', [500, ['error' => ['code' => 'x', 'message' => 'x']]]);

        $this->assertNull(hetznercloud_TypeAvailable($this->params, 'cx22', 'fsn1'));
    }

    public function testOutOfStockFailsWithoutTryingAnotherLocation(): void
    {
        $this->api->on('GET server_types', $this->catalog());
        $this->api->on('POST servers', [412, ['error' => ['code' => 'resource_unavailable', 'message' => 'no capacity']]]);
        $params = ['configoption3' => 'fsn1', 'auto_setup' => 'off'] + $this->params;

        $result = hetznercloud_Provision($params);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('no capacity for', $result['message']);
        $posts = array_values(array_filter($this->api->calls, fn ($c) => $c['method'] === 'POST'));
        $this->assertCount(1, $posts);
        $this->assertSame('fsn1', $posts[0]['body']['location']);
    }
}
