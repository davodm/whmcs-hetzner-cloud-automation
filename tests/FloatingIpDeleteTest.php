<?php

final class FloatingIpDeleteTest extends TestCase
{
    public function testDeleteWaitsForUnassignActionBeforeDeleting(): void
    {
        $this->api
            ->on('GET floating_ips', [200, ['floating_ips' => [['id' => 11, 'ip' => '9.9.9.9', 'type' => 'ipv4']]]])
            ->on('POST floating_ips/11/actions/unassign', $this->action(70, 'running'))
            ->on('GET actions/70', [[200, ['action' => ['id' => 70, 'status' => 'running']]], [200, ['action' => ['id' => 70, 'status' => 'success']]]])
            ->on('DELETE floating_ips/11', [204, []]);

        hetznercloud_SyncResources(7, 'floating_ip', [['id' => 11, 'name' => '9.9.9.9']]);

        $result = hetznercloud_DeleteFloatingIp($this->params, 11);

        $this->assertTrue($result['success'], $result['message']);

        $seq = $this->api->sequence();
        $unassign = array_search('POST floating_ips/11/actions/unassign', $seq, true);
        $lastPoll = array_keys(array_filter($seq, fn ($c) => $c === 'GET actions/70'));
        $delete = array_search('DELETE floating_ips/11', $seq, true);

        $this->assertCount(2, $lastPoll, 'polled until success');
        $this->assertGreaterThan(end($lastPoll), $delete, 'delete only after the action finished');
        $this->assertLessThan($lastPoll[0], $unassign);
    }

    public function testDeleteIsNotAttemptedWhenUnassignFails(): void
    {
        $this->api
            ->on('POST floating_ips/11/actions/unassign', [200, ['action' => ['id' => 71, 'status' => 'running']]])
            ->on('GET actions/71', [200, ['action' => ['id' => 71, 'status' => 'error']]]);

        hetznercloud_SyncResources(7, 'floating_ip', [['id' => 11, 'name' => '9.9.9.9']]);

        $result = hetznercloud_DeleteFloatingIp($this->params, 11);

        $this->assertFalse($result['success']);
        $this->assertNotContains('DELETE floating_ips/11', $this->api->sequence());
    }
}
