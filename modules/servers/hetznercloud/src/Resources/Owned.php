<?php

declare(strict_types=1);

namespace LastWall\HetznerCloud\Resources;

use LastWall\HetznerCloud\Api\Client;

/**
 * Everything a WHMCS service can own at Hetzner besides its server: ownership
 * checks before a mutation, and ordered, verified cleanup on termination.
 */
final class Owned
{
    /**
     * Resource types with the collection path and extra query to list them.
     * Every type supports the whmcs_service label selector.
     *
     * @var array<string,array{path:string,key:string,query:array<string,string>}>
     */
    public const TYPES = [
        'floating ip' => ['path' => 'floating_ips', 'key' => 'floating_ips', 'query' => []],
        'volume' => ['path' => 'volumes', 'key' => 'volumes', 'query' => []],
        'firewall' => ['path' => 'firewalls', 'key' => 'firewalls', 'query' => []],
        'network' => ['path' => 'networks', 'key' => 'networks', 'query' => []],
        'snapshot' => ['path' => 'images', 'key' => 'images', 'query' => ['type' => 'snapshot']],
        'ssh key' => ['path' => 'ssh_keys', 'key' => 'ssh_keys', 'query' => []],
    ];

    /** API collection => cache type / singular response key. */
    private const COLLECTIONS = [
        'floating_ips' => ['floating_ip', 'floating_ip'],
        'firewalls' => ['firewall', 'firewall'],
        'networks' => ['network', 'network'],
        'volumes' => ['volume', 'volume'],
        'ssh_keys' => ['ssh_key', 'ssh_key'],
        'images' => ['snapshot', 'image'],
    ];

    public function __construct(
        private readonly Client $client,
        private readonly int $serviceId,
        private readonly ?int $serverId,
    ) {
    }

    /** Confirm a resource carries this service's label before mutating it. */
    public function owns(string $collection, int|string $resourceId): bool
    {
        if (!$this->serviceId || !$resourceId || !ctype_digit((string) $resourceId) || !isset(self::COLLECTIONS[$collection])) {
            return false;
        }

        [$cacheType, $singular] = self::COLLECTIONS[$collection];

        // The cache answers instantly for anything we created; Hetzner's
        // label is the real source of truth for the rest.
        if (Tracker::owner($cacheType, $resourceId) === $this->serviceId) {
            return true;
        }

        $response = $this->client->request('GET', "{$collection}/{$resourceId}");

        return $response['success']
            && (int) ($response['data'][$singular]['labels']['whmcs_service'] ?? 0) === $this->serviceId;
    }

    /**
     * Unassign a floating IP, wait for Hetzner to finish, then delete it.
     * Since May 2026 DELETE on an assigned IP fails with must_be_unassigned
     * and unassign is asynchronous, so firing both back to back races.
     *
     * @return string|null error message, null on success (already gone counts)
     */
    public function removeFloatingIp(int|string $id): ?string
    {
        $unassign = $this->client->request('POST', "floating_ips/{$id}/actions/unassign");

        // A 404 means it is already gone; any other failure is real.
        if (!$unassign['success']) {
            return $unassign['code'] === 404 ? null : $unassign['message'];
        }

        $actionId = $unassign['data']['action']['id'] ?? null;

        if ($actionId && !$this->client->waitAction($actionId, 60)) {
            return "Floating IP {$id} did not finish unassigning in time.";
        }

        return $this->delete('floating_ips', $id);
    }

    /**
     * Delete everything this service owns except the server.
     *
     * @return list<string> errors; empty when every delete succeeded
     */
    public function destroyAll(): array
    {
        $errors = [];

        foreach (self::TYPES as $label => $type) {
            $list = $this->list($type);

            if (!$list['success']) {
                $errors[] = "{$label} listing: " . $list['message'];
                continue;
            }

            foreach ($list['items'] as $item) {
                $error = $this->destroy($label, $item['id']);

                if ($error !== null) {
                    $errors[] = "{$label} {$item['id']}: {$error}";
                }
            }
        }

        return $errors;
    }

    /**
     * Resources still labelled as belonging to the service. A listing failure
     * is reported as an entry, because we cannot prove nothing remains.
     *
     * @return list<string>
     */
    public function remaining(): array
    {
        $remaining = [];

        foreach (self::TYPES as $label => $type) {
            $list = $this->list($type);

            if (!$list['success']) {
                $remaining[] = "{$label} listing failed: " . $list['message'];
                continue;
            }

            foreach ($list['items'] as $item) {
                $remaining[] = "{$label} {$item['id']}";
            }
        }

        return $remaining;
    }

    /**
     * @param array{path:string,key:string,query:array<string,string>} $type
     * @return array<string,mixed>
     */
    private function list(array $type): array
    {
        return $this->client->collection(
            $type['path'],
            $type['key'],
            ['label_selector' => Tracker::selector($this->serviceId)] + $type['query']
        );
    }

    /** Delete one resource, detaching it first when Hetzner requires that. */
    private function destroy(string $label, int|string $id): ?string
    {
        switch ($label) {
            case 'floating ip':
                return $this->removeFloatingIp($id);

            case 'volume':
                $detach = $this->client->request('POST', "volumes/{$id}/actions/detach");
                if ($detach['success'] && !$this->waitFor($detach)) {
                    return 'detach did not finish in time';
                }
                break;

            case 'firewall':
                if ($this->serverId) {
                    $remove = $this->client->request('POST', "firewalls/{$id}/actions/remove_from_resources", [
                        'remove_from' => [['type' => 'server', 'server' => ['id' => $this->serverId]]],
                    ]);
                    if ($remove['success'] && !$this->waitFor($remove)) {
                        return 'removal from server did not finish in time';
                    }
                }
                break;

            case 'network':
                if ($this->serverId) {
                    $detach = $this->client->request('POST', "servers/{$this->serverId}/actions/detach_from_network", [
                        'network' => (int) $id,
                    ]);
                    if ($detach['success'] && !$this->waitFor($detach)) {
                        return 'detach did not finish in time';
                    }
                }
                break;
        }

        return $this->delete(self::TYPES[$label]['path'], $id);
    }

    private function delete(string $path, int|string $id): ?string
    {
        $delete = $this->client->request('DELETE', "{$path}/{$id}");

        return ($delete['success'] || $delete['code'] === 404) ? null : $delete['message'];
    }

    /** @param array<string,mixed> $response */
    private function waitFor(array $response): bool
    {
        $actionId = $response['data']['action']['id'] ?? null;

        return !$actionId || $this->client->waitAction($actionId, 60);
    }
}
