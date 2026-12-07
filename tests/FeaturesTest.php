<?php

use Illuminate\Database\Capsule\Manager as Capsule;
use LastWall\HetznerCloud\Provision\Reconciler;
use LastWall\HetznerCloud\Whmcs\Services;

final class FeaturesTest extends TestCase
{
    public function testIpColumnsLeaveDedicatedIpEmptyForIpv6Only(): void
    {
        $this->assertSame(
            ['dedicatedip' => '', 'assignedips' => '2a01:4f8::/64'],
            Services::ipColumns('', '2a01:4f8::/64')
        );
        $this->assertSame(
            ['dedicatedip' => '1.2.3.4', 'assignedips' => "1.2.3.4\n2a01::/64\n9.9.9.9"],
            Services::ipColumns('1.2.3.4', '2a01::/64', ['9.9.9.9', '1.2.3.4'])
        );
    }

    public function testCreateSendsIpv4DisabledForIpv6OnlyProducts(): void
    {
        $params = ['configoption18' => 'ipv6'] + $this->params;
        $params['customfields'] = [];

        $this->api->on('POST servers', [201, [
            'server' => ['id' => 600, 'public_net' => ['ipv4' => null, 'ipv6' => ['ip' => '2a01:4f8:1::/64']]],
            'action' => ['id' => 5, 'status' => 'running'],
        ]]);

        hetznercloud_CreateAccount($params);

        $body = null;
        foreach ($this->api->calls as $call) {
            if ($call['method'] === 'POST' && $call['path'] === 'servers') {
                $body = $call['body'];
            }
        }

        $this->assertSame(['enable_ipv4' => false, 'enable_ipv6' => true], $body['public_net'] ?? null);

        $row = Capsule::table('tblhosting')->find(7);
        $this->assertSame('', $row->dedicatedip);
        $this->assertSame('2a01:4f8:1::/64', $row->assignedips);
    }

    public function testPrimaryIpListIncludesServerAddressesAndLabelled(): void
    {
        $this->api
            ->on('GET primary_ips', [200, ['primary_ips' => [['id' => 2, 'ip' => '5.5.5.5', 'type' => 'ipv4', 'assignee_id' => null]]]])
            ->on('GET servers/555', [200, ['server' => ['id' => 555, 'public_net' => ['ipv4' => ['id' => 1], 'ipv6' => ['id' => 3]]]]])
            ->on('GET primary_ips/1', [200, ['primary_ip' => ['id' => 1, 'ip' => '1.1.1.1', 'type' => 'ipv4', 'assignee_id' => 555, 'dns_ptr' => [['dns_ptr' => 'a.example']]]]])
            ->on('GET primary_ips/3', [200, ['primary_ip' => ['id' => 3, 'ip' => '2a01::', 'type' => 'ipv6', 'assignee_id' => 555]]]);

        $list = hetznercloud_ListPrimaryIps($this->params);

        $this->assertTrue($list['success']);
        $this->assertSame([2, 1, 3], array_column($list['data'], 'id'));
        $this->assertTrue($list['data'][1]['assigned']);
        $this->assertSame('a.example', $list['data'][1]['dns_ptr']);
        $this->assertFalse($list['data'][0]['assigned']);
    }

    public function testPrimaryIpRdnsResetSendsNullAndForeignIpIsRefused(): void
    {
        $this->api
            ->on('GET primary_ips', [200, ['primary_ips' => []]])
            ->on('GET servers/555', [200, ['server' => ['id' => 555, 'public_net' => ['ipv4' => ['id' => 1], 'ipv6' => null]]]])
            ->on('GET primary_ips/1', [200, ['primary_ip' => ['id' => 1, 'ip' => '1.1.1.1', 'type' => 'ipv4', 'assignee_id' => 555]]])
            ->on('POST primary_ips/1/actions/change_dns_ptr', $this->action(8));

        $this->assertTrue(hetznercloud_PrimaryIpRdns($this->params, 1, '')['success']);

        $call = array_values(array_filter($this->api->calls, fn ($c) => str_ends_with($c['path'], 'change_dns_ptr')))[0];
        $this->assertSame(['ip' => '1.1.1.1', 'dns_ptr' => null], $call['body']);

        $this->assertFalse(hetznercloud_PrimaryIpRdns($this->params, 99, 'x.example')['success']);
        $this->assertNotContains('POST primary_ips/99/actions/change_dns_ptr', $this->api->sequence());
    }

    public function testPrimaryIpAssignAndUnassignWaitForAction(): void
    {
        $this->api
            ->on('GET primary_ips', [200, ['primary_ips' => [['id' => 2, 'ip' => '5.5.5.5', 'type' => 'ipv4', 'assignee_id' => null]]]])
            ->on('GET servers/555', [200, ['server' => ['id' => 555, 'public_net' => []]]])
            ->on('POST primary_ips/2/actions/assign', $this->action(9, 'running'))
            ->on('POST primary_ips/2/actions/unassign', $this->action(10, 'running'))
            ->on('GET actions/9', [200, ['action' => ['id' => 9, 'status' => 'success']]])
            ->on('GET actions/10', [200, ['action' => ['id' => 10, 'status' => 'error']]]);

        $this->assertTrue(hetznercloud_AssignPrimaryIp($this->params, 2, true)['success']);

        $assign = array_values(array_filter($this->api->calls, fn ($c) => str_ends_with($c['path'], 'actions/assign')))[0];
        $this->assertEquals(['assignee_type' => 'server', 'assignee_id' => 555], $assign['body']);

        $this->assertFalse(hetznercloud_AssignPrimaryIp($this->params, 2, false)['success'], 'failed action is reported');
    }

    public function testReconcileSyncsFloatingIpsIntoAssignedIps(): void
    {
        $server = ['id' => 555, 'status' => 'running', 'labels' => ['whmcs_service' => '7'],
            'public_net' => ['ipv4' => ['ip' => '1.1.1.1'], 'ipv6' => ['ip' => '2a01::/64']]];

        $this->api
            ->on('GET servers', [200, ['servers' => [$server]]])
            ->on('GET floating_ips', [200, ['floating_ips' => [
                ['id' => 11, 'ip' => '9.9.9.9', 'server' => 555, 'labels' => ['whmcs_service' => '7']],
                ['id' => 12, 'ip' => '8.8.8.8', 'server' => null, 'labels' => ['whmcs_service' => '7']],
            ]]]);
        Capsule::table('tblhosting')->where('id', 7)->update(['dedicatedip' => '1.1.1.1', 'assignedips' => "1.1.1.1\n2a01::/64"]);
        hetznercloud_TrackResource(7, 'server', 555);

        $report = (new Reconciler(hetznercloud_Client($this->params)))->run(false);
        $this->assertSame('ip_drift', $report['findings'][0]['kind']);
        $this->assertFalse($report['findings'][0]['fixed']);
        $this->assertSame("1.1.1.1\n2a01::/64", Capsule::table('tblhosting')->find(7)->assignedips, 'read-only by default');

        $report = (new Reconciler(hetznercloud_Client($this->params)))->run(true);
        $this->assertTrue($report['findings'][0]['fixed']);
        $this->assertSame("1.1.1.1\n2a01::/64\n9.9.9.9", Capsule::table('tblhosting')->find(7)->assignedips);

        $this->assertSame([], (new Reconciler(hetznercloud_Client($this->params)))->run(false)['findings'], 'in sync afterwards');
    }

    public function testAttachIsoRejectsWrongArchitecture(): void
    {
        $this->api
            ->on('GET servers/555', [200, ['server' => ['id' => 555, 'server_type' => ['architecture' => 'x86']]]])
            ->on('GET isos', [200, ['isos' => [['id' => 1, 'name' => 'arm.iso', 'description' => 'Arm', 'architecture' => 'arm']]]])
            ->on('POST servers/555/actions/attach_iso', $this->action(20));

        $this->assertFalse(hetznercloud_AttachIso($this->params, 'arm.iso')['success']);
        $this->assertNotContains('POST servers/555/actions/attach_iso', $this->api->sequence());
    }

    public function testRebuildDetachesMountedIsoFirst(): void
    {
        $this->api
            ->on('GET images', [200, ['images' => [['id' => 9, 'name' => 'ubuntu-24.04', 'type' => 'system']]]])
            ->on('GET servers/555', [200, ['server' => ['id' => 555, 'iso' => ['name' => 'x']]]])
            ->on('POST servers/555/actions/detach_iso', $this->action(21, 'running'))
            ->on('GET actions/21', [200, ['action' => ['id' => 21, 'status' => 'success']]])
            ->on('POST servers/555/actions/rebuild', [201, ['action' => ['id' => 22, 'status' => 'running']]]);

        $this->assertTrue(hetznercloud_Rebuild($this->params, 'ubuntu-24.04')['success']);

        $seq = $this->api->sequence();
        $this->assertLessThan(
            array_search('POST servers/555/actions/rebuild', $seq, true),
            array_search('POST servers/555/actions/detach_iso', $seq, true)
        );
    }

    public function testHistoryUsesPerServerActionsEndpoint(): void
    {
        $this->api->on('GET servers/555/actions', [200, ['actions' => [['id' => 1, 'command' => 'poweron', 'status' => 'success']]]]);

        $result = hetznercloud_History($this->params);

        $this->assertSame('poweron', $result['data'][0]['command']);
        $this->assertStringContainsString('sort=started', urldecode($this->api->calls[0]['query']));
    }

    public function testRebuildRefusesImagesOutsideThePublicCatalogue(): void
    {
        $this->api
            ->on('GET images', [200, ['images' => [['id' => 9, 'name' => 'ubuntu-24.04', 'type' => 'system']]]])
            ->on('POST servers/555/actions/rebuild', [201, ['action' => ['id' => 22, 'status' => 'running']]]);

        $this->assertFalse(hetznercloud_Rebuild($this->params, '4242')['success']);
        $this->assertNotContains('POST servers/555/actions/rebuild', $this->api->sequence());
    }

    public function testAttachIsoRefusesPrivateIso(): void
    {
        $this->api
            ->on('GET servers/555', [200, ['server' => ['id' => 555, 'server_type' => ['architecture' => 'x86']]]])
            ->on('GET isos', [200, ['isos' => [['id' => 5, 'name' => 'other.iso', 'type' => 'private', 'architecture' => 'x86']]]])
            ->on('POST servers/555/actions/attach_iso', $this->action(20));

        $this->assertFalse(hetznercloud_AttachIso($this->params, 'other.iso')['success']);
        $this->assertNotContains('POST servers/555/actions/attach_iso', $this->api->sequence());
    }

    public function testModuleLogMasksPasswords(): void
    {
        \LastWall\HetznerCloud\Support\Env::log('x', [], ['root_password' => 'S3cret!', 'nested' => ['wss_url' => 'wss://h/t']]);

        $this->assertSame(['S3cret!', 'wss://h/t'], $GLOBALS['HC_LOG_REPLACE']);
    }
}
