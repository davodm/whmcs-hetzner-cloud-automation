<?php

use Illuminate\Database\Capsule\Manager as Capsule;
use LastWall\HetznerCloud\Provision\Reconciler;
use LastWall\HetznerCloud\Queue\Queue;
use LastWall\HetznerCloud\Queue\Worker;

final class QueueTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Queue::install();
    }

    public function testEnqueueIsIdempotentPerServiceAndType(): void
    {
        $a = Queue::enqueue(7, 'terminate');
        $b = Queue::enqueue(7, 'terminate');

        $this->assertSame($a, $b);
        $this->assertNotSame($a, Queue::enqueue(7, 'finish_create'));
    }

    public function testClaimedJobIsNotClaimedTwice(): void
    {
        Queue::enqueue(7, 'terminate');

        $this->assertCount(1, Queue::claim());
        $this->assertCount(0, Queue::claim());
    }

    public function testFailureBacksOffThenGivesUpAndAlerts(): void
    {
        $id = Queue::enqueue(7, 'terminate', [], 0, 2);
        $worker = new Worker(['terminate' => fn () => 'still locked']);

        $this->assertSame(['done' => 0, 'retried' => 1, 'failed' => 0], $worker->run());
        $job = Capsule::table(Queue::TABLE)->find($id);
        $this->assertSame('pending', $job->status);
        $this->assertGreaterThan(time(), (int) $job->run_at);
        $this->assertSame(0, $worker->run()['retried'], 'not due yet while backing off');

        Capsule::table(Queue::TABLE)->where('id', $id)->update(['run_at' => 0]);
        $this->assertSame(1, $worker->run()['failed']);
        $job = Capsule::table(Queue::TABLE)->find($id);
        $this->assertSame('failed', $job->status);
        $this->assertSame('still locked', $job->last_error);

        Queue::retry($id);
        $this->assertSame('pending', Capsule::table(Queue::TABLE)->find($id)->status);
    }

    public function testSuccessCompletesAndThrowingHandlerIsRetried(): void
    {
        Queue::enqueue(1, 'ok');
        Queue::enqueue(2, 'boom');
        $stats = (new Worker(['ok' => fn () => null, 'boom' => function () {
            throw new RuntimeException('x');
        }]))->run();

        $this->assertSame(['done' => 1, 'retried' => 1, 'failed' => 0], $stats);
    }

    public function testBackoffGrowsAndIsCapped(): void
    {
        $this->assertGreaterThan(Queue::backoff(1), Queue::backoff(3));
        $this->assertSame(3600, Queue::backoff(30));
    }

    public function testCreateFinishesInBackground(): void
    {
        $this->api
            ->on('POST servers', [201, [
                'server' => ['id' => 555, 'public_net' => ['ipv4' => ['ip' => '1.2.3.4'], 'ipv6' => ['ip' => '2001:db8::/64']]],
                'action' => ['id' => 9, 'status' => 'running'], 'root_password' => 'pw',
            ]])
            ->on('GET server_types', [200, ['server_types' => []]])
            ->on('GET actions/9', [200, ['action' => ['id' => 9, 'status' => 'success']]]);
        Capsule::table('tblhosting')->update(['dedicatedip' => '']);

        $params = $this->params;
        $params['customfields'] = [];
        $params['configoptions'] = ['backups' => 'on'];
        $result = hetznercloud_Provisioner($params)->create();

        $this->assertTrue($result->success);
        $this->assertNotContains('GET actions/9', $this->api->sequence(), 'create does not wait');
        $this->assertNotContains('POST servers/555/actions/enable_backup', $this->api->sequence());

        $job = Capsule::table(Queue::TABLE)->first();
        $this->assertSame('finish_create', $job->type);
    }

    public function testFinishCreateJobWaitsThenAddsExtras(): void
    {
        $this->api
            ->on('GET actions/9', [200, ['action' => ['id' => 9, 'status' => 'success']]])
            ->on('POST servers/555/actions/enable_backup', $this->action(10));

        $payload = [
            // Jobs never store the token; cron resolves it from the server entry.
            'params' => \LastWall\HetznerCloud\Provision\Provisioner::jobParams($this->params, 555)
                + ['serveraccesshash' => $this->params['serveraccesshash']],
            'action_id' => 9,
            'options' => ['backups' => true, 'volume_size' => 0, 'floating_ips' => 0],
        ];

        $this->assertNull(hetznercloud_QueueHandlers()['finish_create']($payload));
        $this->assertSame(['GET actions/9', 'POST servers/555/actions/enable_backup'], $this->api->sequence());
    }

    public function testReconcilerReportsAndRepairs(): void
    {
        Capsule::table('tblhosting')->truncate();
        Capsule::table('tblhosting')->insert([
            ['id' => 7, 'domainstatus' => 'Suspended'],
            ['id' => 8, 'domainstatus' => 'Terminated'],
        ]);
        $this->api->on('GET servers', [200, ['servers' => [
            ['id' => 1, 'status' => 'running', 'labels' => ['whmcs_service' => '7']],
            ['id' => 2, 'status' => 'off', 'labels' => ['whmcs_service' => '8']],
            ['id' => 3, 'status' => 'off', 'labels' => ['whmcs_service' => '99']],
        ]]])->on('POST servers/1/actions/poweroff', $this->action(5));

        $report = (new Reconciler(hetznercloud_Client($this->params)))->run(false);
        $kinds = array_column($report['findings'], 'kind');
        sort($kinds);
        $this->assertSame(['orphan', 'suspended_running', 'terminated_leftover'], $kinds);
        $this->assertNotContains('POST servers/1/actions/poweroff', $this->api->sequence());
        $this->assertSame(0, Capsule::table(Queue::TABLE)->count());

        $report = (new Reconciler(hetznercloud_Client($this->params)))->run(true);
        $this->assertContains('POST servers/1/actions/poweroff', $this->api->sequence());
        $this->assertSame(1, Capsule::table(Queue::TABLE)->where('type', 'terminate')->count());
    }

    public function testReconcilerStaysSilentWhenListingFails(): void
    {
        $this->api->on('GET servers', [500, ['error' => ['code' => 'server_error', 'message' => 'boom']]]);

        $report = (new Reconciler(hetznercloud_Client($this->params)))->run();

        $this->assertFalse($report['ok']);
        $this->assertSame([], $report['findings']);
    }
}
