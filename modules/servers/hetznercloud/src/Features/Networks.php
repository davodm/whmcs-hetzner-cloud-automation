<?php

declare(strict_types=1);

namespace LastWall\HetznerCloud\Features;

use LastWall\HetznerCloud\Catalog\Catalog;
use LastWall\HetznerCloud\Resources\Tracker;
use LastWall\HetznerCloud\Resources\Volumes;
use LastWall\HetznerCloud\Support\Env;
use LastWall\HetznerCloud\Support\Result;
use LastWall\HetznerCloud\Whmcs\ConfigOptions;

/** Private networks owned by one service. */
final class Networks extends Feature
{
    public function list(): Result
    {
        $result = $this->client->collection('networks', 'networks', ['label_selector' => Tracker::selector($this->serviceId())]);

        if (!$result['success']) {
            return Result::fail($result['message']);
        }

        $serverId = (int) $this->serverId();
        $networks = [];

        foreach ($result['items'] as $network) {
            $networks[] = [
                'id' => $network['id'],
                'name' => $network['name'],
                'ip_range' => $network['ip_range'],
                'attached' => in_array($serverId, array_map('intval', (array) ($network['servers'] ?? [])), true),
                'subnets' => array_map(static fn (array $s): array => [
                    'type' => $s['type'] ?? 'cloud',
                    'ip_range' => $s['ip_range'] ?? '',
                    'network_zone' => $s['network_zone'] ?? '',
                    'gateway' => $s['gateway'] ?? '',
                ], (array) ($network['subnets'] ?? [])),
                'routes' => array_map(static fn (array $r): array => [
                    'destination' => $r['destination'] ?? '',
                    'gateway' => $r['gateway'] ?? '',
                ], (array) ($network['routes'] ?? [])),
            ];
        }

        Tracker::sync($this->serviceId(), 'network', array_map(
            static fn (array $n): array => ['id' => $n['id'], 'name' => $n['name']],
            $networks
        ));

        return Result::ok('', $networks);
    }

    public function create(string $name, string $ipRange = '10.0.0.0/16'): Result
    {
        $limit = ConfigOptions::resolve($this->params)['network_limit'];

        if ($limit <= 0) {
            return $this->refused();
        }

        $existing = $this->list();

        if ($existing->success && count((array) $existing->data) >= $limit) {
            return Result::fail(Env::t('limit_reached', ['limit' => $limit]));
        }

        if (!preg_match('#^10\.\d{1,3}\.\d{1,3}\.\d{1,3}/\d{1,2}$#', $ipRange)
            && !preg_match('#^172\.(1[6-9]|2\d|3[01])\.\d{1,3}\.\d{1,3}/\d{1,2}$#', $ipRange)
            && !preg_match('#^192\.168\.\d{1,3}\.\d{1,3}/\d{1,2}$#', $ipRange)) {
            return Result::fail('IP range must be inside 10.0.0.0/8, 172.16.0.0/12 or 192.168.0.0/16.');
        }

        $response = $this->client->request('POST', 'networks', [
            'name' => Volumes::safeName($name, 'net-' . $this->serviceId()),
            'ip_range' => $ipRange,
            'labels' => Tracker::labels($this->params),
        ]);

        if (!$response['success']) {
            return Result::fail($response['message']);
        }

        $network = (array) ($response['data']['network'] ?? []);

        if (!empty($network['id'])) {
            Tracker::track($this->serviceId(), 'network', $network['id'], $network['name'] ?? '');
        }

        return Result::ok(Env::t('success'), $network);
    }

    public function delete(int|string $networkId): Result
    {
        if (!$this->owned()->owns('networks', $networkId)) {
            return $this->refused();
        }

        $response = $this->client->request('DELETE', "networks/{$networkId}");

        if (!$response['success']) {
            return Result::fail($response['message']);
        }

        Tracker::untrack('network', $networkId);

        return Result::ok(Env::t('success'));
    }

    /** @param array<string,mixed> $data network_zone (optional), ip_range */
    public function subnet(int|string $networkId, bool $add, array $data = []): Result
    {
        if (!$this->owned()->owns('networks', $networkId)) {
            return $this->refused();
        }

        if (!$add) {
            return $this->done($this->client->request('POST', "networks/{$networkId}/actions/delete_subnet", [
                'ip_range' => $data['ip_range'] ?? '',
            ]));
        }

        $body = [
            'type' => 'cloud',
            'network_zone' => ($data['network_zone'] ?? '') ?: $this->zoneForLocation(ConfigOptions::resolve($this->params)['location']),
            'ip_range' => $data['ip_range'] ?? '',
        ];

        if ($body['ip_range'] === '') {
            unset($body['ip_range']);
        }

        return $this->done($this->client->request('POST', "networks/{$networkId}/actions/add_subnet", $body));
    }

    public function route(int|string $networkId, bool $add, string $destination, string $gateway): Result
    {
        if (!$this->owned()->owns('networks', $networkId)) {
            return $this->refused();
        }

        return $this->done($this->client->request('POST', 'networks/' . $networkId . '/actions/' . ($add ? 'add_route' : 'delete_route'), [
            'destination' => $destination,
            'gateway' => $gateway,
        ]));
    }

    public function attach(int|string $networkId, bool $attach = true): Result
    {
        if (!$this->owned()->owns('networks', $networkId)) {
            return $this->refused();
        }

        $serverId = $this->serverId();

        if (!$serverId) {
            return $this->noServer();
        }

        return $this->done($this->client->serverAction(
            $serverId,
            $attach ? 'attach_to_network' : 'detach_from_network',
            ['network' => (int) $networkId]
        ));
    }

    /** Network zone that matches a location (eu-central, us-east, ...). */
    public function zoneForLocation(string $locationName): string
    {
        foreach ((new Catalog($this->client))->locations() as $location) {
            if ($location['name'] === $locationName && $location['network_zone']) {
                return (string) $location['network_zone'];
            }
        }

        return 'eu-central';
    }
}
