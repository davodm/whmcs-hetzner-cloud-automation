<?php

use LastWall\HetznerCloud\Features\Metrics;

/** Ownership refusal, happy path and API error of the src/Features modules. */
final class FeatureModulesTest extends TestCase
{
    private function owned(string $path, int $id, int $service = 7): self
    {
        $key = rtrim(substr($path, 0, 1) === 'i' ? 'image' : rtrim($path, 's'), 's');
        $this->api->on("GET {$path}/{$id}", [200, [$key => ['id' => $id, 'labels' => ['whmcs_service' => (string) $service]]]]);

        return $this;
    }

    public function testDeleteSnapshotRefusesForeignImage(): void
    {
        $this->owned('images', 40, 99);

        $result = hetznercloud_DeleteImage($this->params, 40);

        $this->assertFalse($result['success']);
        $this->assertNotContains('DELETE images/40', $this->api->sequence());
    }

    public function testDeleteSnapshotHappyPathAndApiError(): void
    {
        $this->owned('images', 41)->api->on('DELETE images/41', [204]);
        $this->assertTrue(hetznercloud_DeleteImage($this->params, 41)['success']);

        $this->owned('images', 42)->api->on('DELETE images/42', [422, ['error' => ['code' => 'invalid_input', 'message' => 'nope']]]);
        $this->assertFalse(hetznercloud_DeleteImage($this->params, 42)['success']);
    }

    public function testSnapshotLimitZeroIsRefused(): void
    {
        $this->api->on('GET images', [200, ['images' => []]]);
        $params = ['configoption12' => '0'] + $this->params;

        $this->assertFalse(hetznercloud_CreateSnapshot($params, 'x')['success']);
        $this->assertNotContains('POST servers/555/actions/create_image', $this->api->sequence());
    }

    public function testFirewallDeleteRefusesForeignAndRemovesOwned(): void
    {
        $this->owned('firewalls', 5, 99);
        $this->assertFalse(hetznercloud_DeleteFirewall($this->params, 5)['success']);

        $this->owned('firewalls', 6)->api
            ->on('POST firewalls/6/actions/remove_from_resources', $this->action(1))
            ->on('DELETE firewalls/6', [204]);
        $this->assertTrue(hetznercloud_DeleteFirewall($this->params, 6)['success']);
        $this->assertContains('DELETE firewalls/6', $this->api->sequence());
    }

    public function testSetFirewallRulesDropsInvalidEntries(): void
    {
        $this->owned('firewalls', 7)->api->on('POST firewalls/7/actions/set_rules', $this->action(2));

        $result = hetznercloud_SetFirewallRules($this->params, 7, [
            ['direction' => 'in', 'protocol' => 'tcp', 'port' => '22', 'ips' => ['10.0.0.0/8']],
            ['direction' => 'in', 'protocol' => 'tcp', 'port' => 'abc'],
            ['direction' => 'in', 'protocol' => 'bogus'],
        ]);

        $this->assertTrue($result['success']);
        $body = end($this->api->calls)['body'];
        $this->assertCount(1, $body['rules']);
        $this->assertSame(['10.0.0.0/8'], $body['rules'][0]['source_ips']);
    }

    public function testFirewallBareAddressBecomesSingleHostAndGarbageIsRejected(): void
    {
        $this->owned('firewalls', 7)->api->on('POST firewalls/7/actions/set_rules', $this->action(2));

        $ok = hetznercloud_SetFirewallRules($this->params, 7, [
            ['direction' => 'in', 'protocol' => 'tcp', 'port' => '22', 'ips' => ['1.2.3.4', '2001:db8::1']],
        ]);
        $this->assertTrue($ok['success']);
        $this->assertSame(['1.2.3.4/32', '2001:db8::1/128'], end($this->api->calls)['body']['rules'][0]['source_ips']);

        foreach (['garbage', '1.2.3.4/33', '1.2.3.4/x'] as $bad) {
            $this->assertFalse(hetznercloud_SetFirewallRules($this->params, 7, [
                ['direction' => 'in', 'protocol' => 'tcp', 'port' => '22', 'ips' => [$bad]],
            ])['success'], $bad);
        }
    }

    public function testNetworkDeleteRefusesForeign(): void
    {
        $this->owned('networks', 8, 99);

        $this->assertFalse(hetznercloud_DeleteNetwork($this->params, 8)['success']);
        $this->assertNotContains('DELETE networks/8', $this->api->sequence());
    }

    public function testPowerActionRejectsUnknownActionAndPostsKnownOne(): void
    {
        $this->assertFalse(hetznercloud_PowerAction($this->params, 'format_disk')['success']);
        $this->assertSame([], $this->api->calls);

        $this->api->on('POST servers/555/actions/reboot', $this->action(3));
        $this->assertTrue(hetznercloud_PowerAction($this->params, 'reboot')['success']);
    }

    public function testPowerActionReportsApiError(): void
    {
        $this->api->on('POST servers/555/actions/poweron', [423, ['error' => ['code' => 'locked', 'message' => 'locked']]]);

        $this->assertFalse(hetznercloud_PowerAction($this->params, 'poweron')['success']);
    }

    public function testFeaturesNeedAServerId(): void
    {
        $params = ['customfields' => []] + $this->params;

        $this->assertFalse(hetznercloud_PowerAction($params, 'reboot')['success']);
        $this->assertFalse(hetznercloud_Rescue($params, true)['success']);
    }

    public function testFormatBytes(): void
    {
        $this->assertSame('0 B', Metrics::formatBytes(0));
        $this->assertSame('1.5 KB', Metrics::formatBytes(1536, 1));
        $this->assertSame(hetznercloud_FormatBytes(1048576), Metrics::formatBytes(1048576));
    }
}
