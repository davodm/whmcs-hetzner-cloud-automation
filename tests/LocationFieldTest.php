<?php

final class LocationFieldTest extends TestCase
{
    public function testSummaryReadsServerLocationNotDatacenter(): void
    {
        $this->api->on('GET servers/555', [200, ['server' => [
            'id' => 555,
            'name' => 'vps-7',
            'status' => 'running',
            'server_type' => ['name' => 'cx22', 'cores' => 2, 'memory' => 4, 'disk' => 40],
            // No "datacenter" key: Hetzner removed it.
            'location' => ['name' => 'nbg1', 'city' => 'Nuremberg', 'country' => 'DE'],
            'public_net' => ['ipv4' => ['ip' => '1.2.3.4'], 'ipv6' => ['ip' => '2001:db8::/64']],
        ]]]);

        $summary = hetznercloud_Summary($this->params, hetznercloud_Options($this->params));

        $this->assertSame('Nuremberg', $summary['location']);
        $this->assertSame('DE', $summary['country']);
        $this->assertSame('nbg1', $summary['datacenter']);
    }

    public function testDeadDatacentersEndpointWrapperIsGone(): void
    {
        $this->assertFalse(function_exists('hetznercloud_Datacenters'));
    }
}
