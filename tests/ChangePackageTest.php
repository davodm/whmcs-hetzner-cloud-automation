<?php

final class ChangePackageTest extends TestCase
{
    private function server(string $status = 'running', int $disk = 40, string $type = 'cx22'): array
    {
        return [200, ['server' => ['id' => 555, 'status' => $status, 'location' => ['name' => 'fsn1'],
            'primary_disk_size' => $disk, 'server_type' => ['name' => $type, 'disk' => $disk], 'backup_window' => null]]];
    }

    private function catalog(): array
    {
        $t = fn ($name, $disk, $locs) => ['id' => $disk, 'name' => $name, 'disk' => $disk,
            'locations' => array_map(fn ($l) => ['name' => $l], $locs),
            'prices' => array_map(fn ($l) => ['location' => $l, 'price_monthly' => ['net' => '5']], $locs)];

        return [200, ['server_types' => [$t('cx22', 40, ['fsn1']), $t('cx32', 80, ['fsn1']), $t('cx12', 20, ['fsn1']), $t('ash-only', 80, ['ash'])],
            'meta' => ['pagination' => ['next_page' => null]]]];
    }

    private function writes(): array
    {
        return array_values(array_map(fn ($c) => $c['path'], array_filter($this->api->calls, fn ($c) => $c['method'] === 'POST')));
    }

    private function change(string $type)
    {
        $params = ['configoption2' => $type] + $this->params;

        return hetznercloud_ChangePackage($params);
    }

    public function testDiskDowngradeRefusedBeforePowerOff(): void
    {
        $this->api->on('GET servers/555', $this->server())->on('GET server_types', $this->catalog());

        $this->assertStringContainsString('cannot be undone', $this->change('cx12'));
        $this->assertSame([], $this->writes());
    }

    public function testUnavailableInServerLocationRefused(): void
    {
        $this->api->on('GET servers/555', $this->server())->on('GET server_types', $this->catalog());

        $this->assertStringContainsString('not available in fsn1', $this->change('ash-only'));
        $this->assertSame([], $this->writes());
    }

    public function testUpgradeRestoresPowerAndUpgradesDisk(): void
    {
        $ok = [201, ['action' => ['id' => 1, 'status' => 'success']]];
        $this->api->on('GET servers/555', $this->server())->on('GET server_types', $this->catalog())
            ->on('GET actions/1', [200, ['action' => ['id' => 1, 'status' => 'success']]])
            ->on('POST servers/555/actions/poweroff', $ok)
            ->on('POST servers/555/actions/change_type', $ok)
            ->on('POST servers/555/actions/poweron', $ok);

        $this->assertSame('success', $this->change('cx32'));
        $this->assertSame(['servers/555/actions/poweroff', 'servers/555/actions/change_type', 'servers/555/actions/poweron'], $this->writes());
        $body = array_values(array_filter($this->api->calls, fn ($c) => str_ends_with($c['path'], 'change_type')))[0]['body'];
        $this->assertTrue($body['upgrade_disk']);
    }

    public function testPowerRestoredWhenChangeActionFails(): void
    {
        $ok = [201, ['action' => ['id' => 1, 'status' => 'success']]];
        $this->api->on('GET servers/555', $this->server())->on('GET server_types', $this->catalog())
            ->on('GET actions/1', [200, ['action' => ['id' => 1, 'status' => 'success']]])
            ->on('GET actions/2', [200, ['action' => ['id' => 2, 'status' => 'error']]])
            ->on('POST servers/555/actions/poweroff', $ok)
            ->on('POST servers/555/actions/change_type', [201, ['action' => ['id' => 2, 'status' => 'running']]])
            ->on('POST servers/555/actions/poweron', $ok);

        $this->assertStringStartsWith('Error:', $this->change('cx32'));
        $writes = $this->writes();
        $this->assertSame('servers/555/actions/poweron', end($writes));
    }
}
