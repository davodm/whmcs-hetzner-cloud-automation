<?php

declare(strict_types=1);

namespace LastWall\HetznerCloud\Provision;

use LastWall\HetznerCloud\Api\Client;
use LastWall\HetznerCloud\Queue\Queue;
use LastWall\HetznerCloud\Resources\Tracker;
use LastWall\HetznerCloud\Whmcs\Services;

/**
 * Compares WHMCS service state with what exists at Hetzner. Read-only unless
 * $repair is set, in which case it only does the safe fixes: power off a
 * suspended server, queue a terminate for a terminated service. Missing
 * servers and orphans are only ever reported.
 */
final class Reconciler
{
    public function __construct(private readonly Client $client)
    {
    }

    /**
     * @return array{ok:bool,error:string,at:int,repair:bool,findings:list<array{service:int,kind:string,detail:string,fixed:bool}>}
     */
    public function run(bool $repair = false): array
    {
        $report = ['ok' => true, 'error' => '', 'at' => time(), 'repair' => $repair, 'findings' => []];

        $list = $this->client->collection('servers', 'servers', ['label_selector' => 'whmcs']);

        if (!$list['success']) {
            // Without a trustworthy listing, "server missing" findings would be false alarms.
            return ['ok' => false, 'error' => $list['message']] + $report;
        }

        /** @var array<int,list<array<string,mixed>>> $byService */
        $byService = [];
        foreach ($list['items'] as $server) {
            $byService[(int) ($server['labels']['whmcs_service'] ?? 0)][] = $server;
        }

        $known = [];
        foreach (Services::moduleServices() as $service) {
            $id = (int) $service->id;
            $known[$id] = true;
            $servers = $byService[$id] ?? [];

            switch ($service->domainstatus) {
                case 'Suspended':
                    foreach ($servers as $server) {
                        if (($server['status'] ?? '') === 'running') {
                            $report['findings'][] = $this->poweroff($id, $server, $repair);
                        }
                    }
                    break;

                case 'Terminated':
                case 'Cancelled':
                    foreach ($servers as $server) {
                        $report['findings'][] = $this->leftover($service, $server, $repair);
                    }
                    $report = $this->trackedLeftovers($report, $id, $servers);
                    break;

                case 'Active':
                    if (!$servers && Tracker::tracked($id, 'server') && !$this->provisioning($id)) {
                        $report['findings'][] = $this->finding($id, 'missing', 'Active in WHMCS but no server exists at Hetzner.');
                    }
                    break;
            }
        }

        foreach ($byService as $id => $servers) {
            if ($id && !isset($known[$id])) {
                foreach ($servers as $server) {
                    $report['findings'][] = $this->finding($id, 'orphan', "Server {$server['id']} is labelled for a service WHMCS does not have.");
                }
            }
        }

        return $report;
    }

    /**
     * @param array<string,mixed> $server
     * @return array{service:int,kind:string,detail:string,fixed:bool}
     */
    private function poweroff(int $serviceId, array $server, bool $repair): array
    {
        $fixed = false;

        if ($repair) {
            $fixed = $this->client->request('POST', "servers/{$server['id']}/actions/poweroff")['success'];
        }

        return $this->finding($serviceId, 'suspended_running', "Server {$server['id']} is running while the service is suspended.", $fixed);
    }

    /**
     * @param object{id:int,userid:int,packageid:int} $service
     * @param array<string,mixed> $server
     * @return array{service:int,kind:string,detail:string,fixed:bool}
     */
    private function leftover(object $service, array $server, bool $repair): array
    {
        $id = (int) $service->id;

        if ($repair) {
            Queue::enqueue($id, 'terminate', ['params' => Provisioner::jobParams([
                'serviceid' => $id, 'pid' => (int) $service->packageid, 'clientsdetails' => ['userid' => (int) $service->userid],
            ], (int) $server['id'])]);
        }

        return $this->finding($id, 'terminated_leftover', "Server {$server['id']} still exists for a terminated service.", $repair);
    }

    /**
     * Extras (volumes, floating IPs...) the module tracked for a terminated
     * service are billable even when the server is already gone.
     *
     * @param array{ok:bool,error:string,at:int,repair:bool,findings:list<array{service:int,kind:string,detail:string,fixed:bool}>} $report
     * @param list<array<string,mixed>> $servers
     * @return array{ok:bool,error:string,at:int,repair:bool,findings:list<array{service:int,kind:string,detail:string,fixed:bool}>}
     */
    private function trackedLeftovers(array $report, int $serviceId, array $servers): array
    {
        $extras = array_filter(Tracker::tracked($serviceId), static fn (array $row): bool => $row['type'] !== 'server');

        if ($extras && !$servers) {
            $names = array_map(static fn (array $row): string => $row['type'] . ' ' . $row['resource_id'], $extras);
            $report['findings'][] = $this->finding($serviceId, 'terminated_leftover', 'Tracked resources remain: ' . implode(', ', $names));
        }

        return $report;
    }

    private function provisioning(int $serviceId): bool
    {
        return in_array($serviceId, array_map(
            static fn (object $job): int => (int) $job->service_id,
            array_filter(Queue::recent(500), static fn (object $job): bool => $job->type === 'finish_create' && $job->status === 'pending')
        ), true);
    }

    /** @return array{service:int,kind:string,detail:string,fixed:bool} */
    private function finding(int $serviceId, string $kind, string $detail, bool $fixed = false): array
    {
        return ['service' => $serviceId, 'kind' => $kind, 'detail' => $detail, 'fixed' => $fixed];
    }
}
