<?php

declare(strict_types=1);

namespace LastWall\HetznerCloud\Resources;

use LastWall\HetznerCloud\Api\Client;
use LastWall\HetznerCloud\Support\Result;
use LastWall\HetznerCloud\Whmcs\ConfigOptions;
use LastWall\HetznerCloud\Whmcs\Services;

/** Floating IPs owned by one service. */
final class FloatingIps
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
        $result = $this->client->collection('floating_ips', 'floating_ips', [
            'label_selector' => Tracker::selector($this->serviceId()),
        ]);

        if (!$result['success']) {
            return Result::fail((string) $result['message']);
        }

        $ips = [];
        foreach ($result['items'] as $ip) {
            $ips[] = [
                'id' => $ip['id'],
                'ip' => $ip['ip'],
                'type' => $ip['type'],
                'server' => $ip['server'] ?? null,
                'description' => $ip['description'] ?? '',
                'dns_ptr' => $ip['dns_ptr'][0]['dns_ptr'] ?? '',
                'home_location' => $ip['home_location']['name'] ?? '',
                'blocked' => !empty($ip['blocked']),
            ];
        }

        Tracker::sync($this->serviceId(), 'floating_ip', array_map(
            static fn (array $i): array => ['id' => $i['id'], 'name' => $i['ip']],
            $ips
        ));

        return Result::ok('', $ips);
    }

    public function create(string $type = 'ipv4'): Result
    {
        $serverId = Services::serverId($this->params);

        $body = [
            'type' => $type === 'ipv6' ? 'ipv6' : 'ipv4',
            'description' => 'WHMCS service #' . $this->serviceId(),
            'labels' => Tracker::labels($this->params),
        ];

        if ($serverId) {
            $body['server'] = $serverId;
        } else {
            $body['home_location'] = ConfigOptions::resolve($this->params)['location'];
        }

        $response = $this->client->request('POST', 'floating_ips', $body);

        if (!$response['success']) {
            return Result::fail((string) $response['message']);
        }

        $ip = $response['data']['floating_ip'] ?? [];

        if (!empty($ip['id'])) {
            Tracker::track($this->serviceId(), 'floating_ip', $ip['id'], $ip['ip'] ?? '');
        }

        return Result::ok(\LastWall\HetznerCloud\Support\Env::t('success'), $ip);
    }

    /**
     * Make the number of floating IPs per protocol match the product:
     * `floating_ips` addresses of each wanted protocol (`both` = that many
     * IPv4 and IPv6). Surplus addresses are deleted (downgrade); a listing
     * failure changes nothing rather than risk deleting from a partial view.
     *
     * @param array<string,mixed> $options from ConfigOptions::resolve()
     */
    public function reconcile(array $options, Owned $owned): void
    {
        $current = $this->list();

        if (!$current->success) {
            return;
        }

        $protocol = $options['floating_protocol'];
        $count = max(0, (int) $options['floating_ips']);
        $wanted = [
            'ipv4' => in_array($protocol, ['ipv4', 'both'], true) ? $count : 0,
            'ipv6' => in_array($protocol, ['ipv6', 'both'], true) ? $count : 0,
        ];

        foreach ($wanted as $type => $want) {
            $ofType = array_values(array_filter($current->data, static fn (array $ip): bool => $ip['type'] === $type));

            for ($i = count($ofType); $i < $want; $i++) {
                $this->create($type);
            }

            // Newest first: the oldest addresses are the ones customers have in DNS.
            usort($ofType, static fn (array $a, array $b): int => $b['id'] <=> $a['id']);

            foreach (array_slice($ofType, 0, max(0, count($ofType) - $want)) as $surplus) {
                if ($owned->removeFloatingIp($surplus['id']) === null) {
                    Tracker::untrack('floating_ip', $surplus['id']);
                }
            }
        }
    }
}
