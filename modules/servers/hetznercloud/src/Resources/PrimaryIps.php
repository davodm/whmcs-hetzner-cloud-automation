<?php

declare(strict_types=1);

namespace LastWall\HetznerCloud\Resources;

use LastWall\HetznerCloud\Api\Client;
use LastWall\HetznerCloud\Support\Env;
use LastWall\HetznerCloud\Support\Result;
use LastWall\HetznerCloud\Whmcs\Services;

/**
 * Primary IPs of one service: the ones attached to its server (Hetzner creates
 * them unlabelled when it creates the server) plus any labelled for the service.
 * Ownership is therefore decided from the live list, never from a request id.
 */
final class PrimaryIps
{
    /** @param array<string,mixed> $params WHMCS module params */
    public function __construct(private readonly Client $client, private readonly array $params)
    {
    }

    private function serviceId(): int
    {
        return (int) ($this->params['serviceid'] ?? 0);
    }

    public function list(): Result
    {
        $found = $this->client->collection('primary_ips', 'primary_ips', [
            'label_selector' => Tracker::selector($this->serviceId()),
        ]);

        if (!$found['success']) {
            return Result::fail((string) $found['message']);
        }

        /** @var array<int,array<string,mixed>> $byId */
        $byId = [];
        foreach ($found['items'] as $ip) {
            $byId[(int) $ip['id']] = $ip;
        }

        $serverId = Services::serverId($this->params);
        $server = $serverId ? $this->client->request('GET', "servers/{$serverId}") : null;

        foreach (['ipv4', 'ipv6'] as $family) {
            $id = (int) ($server['data']['server']['public_net'][$family]['id'] ?? 0);

            if ($id && !isset($byId[$id])) {
                $own = $this->client->request('GET', "primary_ips/{$id}");

                if ($own['success']) {
                    $byId[$id] = $own['data']['primary_ip'] ?? [];
                }
            }
        }

        $ips = [];
        foreach ($byId as $id => $ip) {
            $ips[] = [
                'id' => $id,
                'ip' => $ip['ip'] ?? '',
                'type' => $ip['type'] ?? '',
                'assigned' => ($ip['assignee_id'] ?? null) !== null,
                'auto_delete' => !empty($ip['auto_delete']),
                'dns_ptr' => $ip['dns_ptr'][0]['dns_ptr'] ?? '',
                'blocked' => !empty($ip['blocked']),
            ];
        }

        return Result::ok('', $ips);
    }

    /** @return array<string,mixed>|null the listed entry, or null when the service does not own it */
    private function owned(int $id): ?array
    {
        $list = $this->list();

        foreach ($list->success ? (array) $list->data : [] as $ip) {
            if ($ip['id'] === $id) {
                return $ip;
            }
        }

        return null;
    }

    /** Set a PTR record; an empty hostname resets it (IPv4) or removes it (IPv6). */
    public function setDnsPtr(int $id, string $hostname): Result
    {
        $ip = $this->owned($id);

        if ($ip === null) {
            return Result::fail(Env::t('feature_disabled'));
        }

        $response = $this->client->request('POST', "primary_ips/{$id}/actions/change_dns_ptr", [
            'ip' => $ip['ip'],
            'dns_ptr' => $hostname !== '' ? $hostname : null,
        ]);

        return $response['success'] ? Result::ok(Env::t('rdns_saved')) : Result::fail((string) $response['message']);
    }

    /**
     * Attach a spare address to the service's server, or detach it. Hetzner
     * only unassigns from a powered-off server and answers with its own error
     * otherwise, which is passed on.
     */
    public function assign(int $id, bool $assign): Result
    {
        if ($this->owned($id) === null) {
            return Result::fail(Env::t('feature_disabled'));
        }

        $serverId = Services::serverId($this->params);

        if ($assign && !$serverId) {
            return Result::fail(Env::t('server_missing'));
        }

        $response = $assign
            ? $this->client->request('POST', "primary_ips/{$id}/actions/assign", ['assignee_type' => 'server', 'assignee_id' => $serverId])
            : $this->client->request('POST', "primary_ips/{$id}/actions/unassign");

        if (!$response['success']) {
            return Result::fail((string) $response['message']);
        }

        $actionId = $response['data']['action']['id'] ?? null;

        if ($actionId && !$this->client->waitAction($actionId, 60)) {
            return Result::fail('Hetzner did not finish the assignment in time.');
        }

        return Result::ok(Env::t('success'));
    }
}
