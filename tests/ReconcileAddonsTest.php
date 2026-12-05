<?php

final class ReconcileAddonsTest extends TestCase
{
    private function ip(int $id, string $type): array
    {
        return ['id' => $id, 'ip' => $type === 'ipv4' ? "1.1.1.$id" : "2001:db8:$id::", 'type' => $type, 'server' => 555,
            'description' => '', 'dns_ptr' => [], 'home_location' => ['name' => 'fsn1'], 'blocked' => false];
    }

    private function reconcile(string $protocol, int $count, array $existing): array
    {
        $this->api
            ->on('GET floating_ips', [200, ['floating_ips' => $existing, 'meta' => ['pagination' => ['next_page' => null]]]])
            ->on('POST floating_ips', [201, ['floating_ip' => ['id' => 99, 'ip' => '9.9.9.9']]])
            ->on('POST floating_ips/3/actions/unassign', [201, ['action' => ['id' => 1, 'status' => 'success']]])
            ->on('POST floating_ips/2/actions/unassign', [201, ['action' => ['id' => 1, 'status' => 'success']]])
            ->on('GET actions/1', [200, ['action' => ['id' => 1, 'status' => 'success']]])
            ->on('DELETE floating_ips/3', [200, []])
            ->on('DELETE floating_ips/2', [200, []]);

        hetznercloud_ReconcileFloatingIps($this->params, ['floating_protocol' => $protocol, 'floating_ips' => $count]);

        return array_map(fn ($c) => $c['method'] . ' ' . $c['path'], array_filter($this->api->calls, fn ($c) => $c['method'] !== 'GET'));
    }

    public function testBothProtocolCreatesEachFamily(): void
    {
        $writes = $this->reconcile('both', 1, []);

        $this->assertSame(['POST floating_ips', 'POST floating_ips'], array_values($writes));
        $types = array_map(fn ($c) => $c['body']['type'], array_filter($this->api->calls, fn ($c) => $c['method'] === 'POST'));
        $this->assertSame(['ipv4', 'ipv6'], array_values($types));
    }

    public function testDowngradeDeletesNewestSurplus(): void
    {
        $writes = $this->reconcile('ipv4', 1, [$this->ip(1, 'ipv4'), $this->ip(2, 'ipv4'), $this->ip(3, 'ipv4')]);

        $this->assertContains('DELETE floating_ips/3', $writes);
        $this->assertContains('DELETE floating_ips/2', $writes);
        $this->assertNotContains('DELETE floating_ips/1', $writes);
    }

    public function testExactCountChangesNothing(): void
    {
        $this->assertSame([], $this->reconcile('ipv4', 1, [$this->ip(1, 'ipv4')]));
    }

    public function testListFailureChangesNothing(): void
    {
        $this->api->on('GET floating_ips', [403, ['error' => ['code' => 'forbidden', 'message' => 'no']]]);

        hetznercloud_ReconcileFloatingIps($this->params, ['floating_protocol' => 'ipv4', 'floating_ips' => 0]);

        $this->assertSame([], array_filter($this->api->calls, fn ($c) => $c['method'] !== 'GET'));
    }
}
