<?php

declare(strict_types=1);

namespace LastWall\HetznerCloud\Features;

use LastWall\HetznerCloud\Resources\Tracker;
use LastWall\HetznerCloud\Resources\Volumes;
use LastWall\HetznerCloud\Support\Env;
use LastWall\HetznerCloud\Support\Result;
use LastWall\HetznerCloud\Whmcs\ConfigOptions;

/** Firewalls owned by one service. */
final class Firewalls extends Feature
{
    public function list(): Result
    {
        $result = $this->client->collection('firewalls', 'firewalls', ['label_selector' => Tracker::selector($this->serviceId())]);

        if (!$result['success']) {
            return Result::fail($result['message']);
        }

        $serverId = $this->serverId();
        $firewalls = [];

        foreach ($result['items'] as $firewall) {
            $applied = false;
            foreach ((array) ($firewall['applied_to'] ?? []) as $resource) {
                if (($resource['type'] ?? '') === 'server' && (int) ($resource['server']['id'] ?? 0) === (int) $serverId) {
                    $applied = true;
                }
            }

            $firewalls[] = [
                'id' => $firewall['id'],
                'name' => $firewall['name'],
                'applied' => $applied,
                'rules' => array_map(static fn (array $rule): array => [
                    'direction' => $rule['direction'],
                    'protocol' => $rule['protocol'],
                    'port' => $rule['port'] ?? '',
                    'source_ips' => $rule['source_ips'] ?? [],
                    'destination_ips' => $rule['destination_ips'] ?? [],
                    'description' => $rule['description'] ?? '',
                ], (array) ($firewall['rules'] ?? [])),
            ];
        }

        Tracker::sync($this->serviceId(), 'firewall', array_map(
            static fn (array $f): array => ['id' => $f['id'], 'name' => $f['name']],
            $firewalls
        ));

        return Result::ok('', $firewalls);
    }

    public function create(string $name, bool $applyToServer = true): Result
    {
        $limit = ConfigOptions::resolve($this->params)['firewall_limit'];

        if ($limit <= 0) {
            return $this->refused();
        }

        $existing = $this->list();

        if ($existing->success && count((array) $existing->data) >= $limit) {
            return Result::fail(Env::t('limit_reached', ['limit' => $limit]));
        }

        $name = Volumes::safeName($name, 'firewall-' . $this->serviceId());
        $body = ['name' => $name, 'labels' => Tracker::labels($this->params), 'rules' => []];
        $serverId = $this->serverId();

        if ($applyToServer && $serverId) {
            $body['apply_to'] = [['type' => 'server', 'server' => ['id' => $serverId]]];
        }

        $response = $this->client->request('POST', 'firewalls', $body);

        if (!$response['success']) {
            return Result::fail($response['message']);
        }

        $firewall = (array) ($response['data']['firewall'] ?? []);

        if (!empty($firewall['id'])) {
            Tracker::track($this->serviceId(), 'firewall', $firewall['id'], $name);
        }

        return Result::ok(Env::t('success'), $firewall);
    }

    /**
     * Replace the rule set, enforcing the per-direction limits.
     *
     * @param list<array<string,mixed>> $rules {direction, protocol, port, ips|source_ips|destination_ips, description}
     */
    public function setRules(int|string $firewallId, array $rules): Result
    {
        if (!$this->owned()->owns('firewalls', $firewallId)) {
            return $this->refused();
        }

        $options = ConfigOptions::resolve($this->params);
        $clean = [];
        $counts = ['in' => 0, 'out' => 0];

        foreach ($rules as $rule) {
            $direction = ($rule['direction'] ?? 'in') === 'out' ? 'out' : 'in';
            $protocol = strtolower((string) ($rule['protocol'] ?? 'tcp'));

            if (!in_array($protocol, ['tcp', 'udp', 'icmp', 'esp', 'gre'], true)) {
                continue;
            }

            $counts[$direction]++;
            $limit = $options[$direction === 'in' ? 'fw_in_limit' : 'fw_out_limit'];

            if ($limit > 0 && $counts[$direction] > $limit) {
                return Result::fail(Env::t('limit_reached', ['limit' => $limit]));
            }

            $entry = [
                'direction' => $direction,
                'protocol' => $protocol,
                'description' => mb_substr((string) ($rule['description'] ?? ''), 0, 255),
            ];

            if (in_array($protocol, ['tcp', 'udp'], true)) {
                $port = trim((string) ($rule['port'] ?? ''));

                if ($port === '' || !preg_match('/^(any|\d{1,5}(-\d{1,5})?)$/', $port)) {
                    continue;
                }

                $entry['port'] = $port;
            }

            $ips = array_values(array_filter(array_map('trim', (array) ($rule['ips'] ?? $rule['source_ips'] ?? $rule['destination_ips'] ?? []))));
            $ips = array_values(array_filter($ips, static fn (string $cidr): bool => (bool) preg_match('#^[0-9a-f:.]+/\d{1,3}$#i', $cidr)));
            $entry[$direction === 'in' ? 'source_ips' : 'destination_ips'] = $ips ?: ['0.0.0.0/0', '::/0'];

            $clean[] = $entry;
        }

        return $this->done($this->client->request('POST', "firewalls/{$firewallId}/actions/set_rules", ['rules' => $clean]));
    }

    public function apply(int|string $firewallId, bool $apply = true): Result
    {
        if (!$this->owned()->owns('firewalls', $firewallId)) {
            return $this->refused();
        }

        $serverId = $this->serverId();

        if (!$serverId) {
            return $this->noServer();
        }

        $resource = [['type' => 'server', 'server' => ['id' => $serverId]]];

        return $this->done($apply
            ? $this->client->request('POST', "firewalls/{$firewallId}/actions/apply_to_resources", ['apply_to' => $resource])
            : $this->client->request('POST', "firewalls/{$firewallId}/actions/remove_from_resources", ['remove_from' => $resource]));
    }

    public function delete(int|string $firewallId): Result
    {
        if (!$this->owned()->owns('firewalls', $firewallId)) {
            return $this->refused();
        }

        $this->apply($firewallId, false);
        $response = $this->client->request('DELETE', "firewalls/{$firewallId}");

        if (!$response['success']) {
            return Result::fail($response['message']);
        }

        Tracker::untrack('firewall', $firewallId);

        return Result::ok(Env::t('success'));
    }
}
