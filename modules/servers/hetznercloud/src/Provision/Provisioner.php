<?php

declare(strict_types=1);

namespace LastWall\HetznerCloud\Provision;

use LastWall\HetznerCloud\Api\Client;
use LastWall\HetznerCloud\Catalog\Catalog;
use LastWall\HetznerCloud\Queue\Queue;
use LastWall\HetznerCloud\Resources\FloatingIps;
use LastWall\HetznerCloud\Resources\Owned;
use LastWall\HetznerCloud\Resources\SshKeys;
use LastWall\HetznerCloud\Resources\Tracker;
use LastWall\HetznerCloud\Resources\Volumes;
use LastWall\HetznerCloud\Support\Env;
use LastWall\HetznerCloud\Support\Result;
use LastWall\HetznerCloud\Whmcs\ConfigOptions;
use LastWall\HetznerCloud\Whmcs\Services;
use LastWall\HetznerCloud\Whmcs\Settings;

/**
 * Service lifecycle: create, suspend, unsuspend, change plan, terminate.
 * Each method returns the string WHMCS expects ('success' or 'Error: ...')
 * except create(), which returns a Result for callers that want the server.
 */
final class Provisioner
{
    /** @param array<string,mixed> $params WHMCS module params */
    public function __construct(
        private readonly Client $client,
        private readonly Catalog $catalog,
        private readonly array $params,
    ) {
    }

    private function serviceId(): int
    {
        return (int) ($this->params['serviceid'] ?? 0);
    }

    /** Create the server plus every extra the product asks for. */
    public function create(): Result
    {
        $options = ConfigOptions::resolve($this->params);
        $name = ConfigOptions::serverName($this->params, $options);

        if ($this->catalog->typeAvailable($options['type'], $options['location']) === false) {
            return Result::fail("Server type {$options['type']} is not available in {$options['location']}.");
        }

        $body = [
            'name' => $name,
            'server_type' => $options['type'],
            'image' => $options['image'],
            'location' => $options['location'],
            'start_after_create' => true,
            'labels' => Tracker::labels($this->params),
        ];

        if ($options['server_ip'] === 'ipv6') {
            $body['public_net'] = ['enable_ipv4' => false, 'enable_ipv6' => true];
        }

        $sshKeyId = (new SshKeys($this->client, $this->params))->importFromOrder();
        if ($sshKeyId) {
            $body['ssh_keys'] = [$sshKeyId];
        }

        $response = $this->client->request('POST', 'servers', $body);

        if (!$response['success']) {
            // No automatic move to another location: the customer paid for this one.
            // The order stays unprovisioned and the admin decides (retry, move, refund).
            $stock = in_array($response['error_code'] ?? '', ['resource_unavailable', 'placement_error'], true);
            $message = $stock
                ? "Hetzner has no capacity for {$options['type']} in {$options['location']} right now: " . $response['message']
                : (string) $response['message'];

            if (function_exists('logActivity')) {
                logActivity("Hetzner Cloud: create failed for service #{$this->serviceId()} - {$message}. Retry later, change the location, or refund the order.");
            }

            return Result::fail($message);
        }

        $server = $response['data']['server'] ?? [];
        $serverId = $server['id'] ?? null;

        if (!$serverId) {
            return Result::fail('Hetzner did not return a server id.');
        }

        Services::setServerId($this->params, $serverId, $name);

        $ipv4 = $server['public_net']['ipv4']['ip'] ?? '';
        $ipv6 = $server['public_net']['ipv6']['ip'] ?? '';

        $update = Services::ipColumns($ipv4, $ipv6) + ['username' => 'root'];
        if (!empty($response['data']['root_password'])) {
            $encrypted = hetznercloud_Encrypt($response['data']['root_password']);
            if ($encrypted !== null) {
                $update['password'] = $encrypted;
            }
        }
        Services::update($this->serviceId(), $update, 'Provision/SaveService');

        $actionId = (int) ($response['data']['action']['id'] ?? 0);

        // Waiting for readiness and building extras can take minutes; WHMCS
        // should not hold the order request open for that. The worker does it.
        if (Settings::get('async_create', 'on') === 'on') {
            Queue::enqueue($this->serviceId(), 'finish_create', [
                'params' => self::jobParams($this->params, (int) $serverId),
                'action_id' => $actionId,
                'options' => $options,
            ]);

            return Result::ok('Server created, finishing in background', ['server' => $server, 'warnings' => []]);
        }

        $warnings = $this->finishCreate($actionId, $options);

        return Result::ok('Server created', ['server' => $server, 'warnings' => $warnings]);
    }

    /**
     * Wait for the create action, then add backups, volume and floating IPs.
     *
     * @param array<string,mixed> $options
     * @return list<string> warnings
     */
    public function finishCreate(int $actionId, array $options): array
    {
        // Follow-up calls are rejected as "locked" until the create action ends.
        if ($actionId) {
            $this->client->waitAction($actionId, 120);
        }

        $warnings = $this->createExtras((int) Services::serverId($this->params), $options);

        if ($warnings) {
            Env::log('Provision/Warnings', $this->serviceId(), $warnings);
        }

        return $warnings;
    }

    /**
     * The slice of WHMCS params a worker needs to act for a service later.
     *
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    public static function jobParams(array $params, int $serverId): array
    {
        return [
            'serviceid' => (int) ($params['serviceid'] ?? 0),
            'pid' => (int) ($params['pid'] ?? 0),
            'clientsdetails' => ['userid' => $params['clientsdetails']['userid'] ?? 0],
            'customfields' => ['serverID' => $serverId],
        ];
    }

    /**
     * @param array<string,mixed> $options
     * @return list<string> warnings
     */
    private function createExtras(int $serverId, array $options): array
    {
        $warnings = [];

        if ($options['backups']) {
            $backup = $this->action($serverId, 'enable_backup');
            if (!$backup['success']) {
                $warnings[] = 'backups: ' . $backup['message'];
            }
        }

        if ($options['volume_size'] > 0) {
            $volume = (new Volumes($this->client, $this->params))
                ->create($options['volume_size'], $options['volume_format'], (bool) $options['automount']);
            if (!$volume->success) {
                $warnings[] = 'volume: ' . $volume->message;
            }
        }

        if ($options['floating_ips'] > 0) {
            $floating = new FloatingIps($this->client, $this->params);
            $protocols = $options['floating_protocol'] === 'both'
                ? ['ipv4', 'ipv6']
                : [$options['floating_protocol'] === 'ipv6' ? 'ipv6' : 'ipv4'];

            for ($i = 0; $i < $options['floating_ips']; $i++) {
                foreach ($protocols as $protocol) {
                    $created = $floating->create($protocol);
                    if (!$created->success) {
                        $warnings[] = 'floating ip: ' . $created->message;
                    }
                }
            }
        }

        return $warnings;
    }

    public function suspend(): string
    {
        return $this->power('poweroff');
    }

    public function unsuspend(): string
    {
        return $this->power('poweron');
    }

    private function power(string $action): string
    {
        $serverId = Services::serverId($this->params);

        if (!$serverId) {
            return 'Error: Server ID is missing.';
        }

        $response = $this->action($serverId, $action);

        return $response['success'] ? 'success' : 'Error: ' . $response['message'];
    }

    /**
     * Remove billable extras first and the server last. If anything is left
     * over, stop and report it: WHMCS then keeps the service so the admin
     * sees the failure, instead of extras being orphaned and billed.
     */
    public function terminate(): string
    {
        $serverId = Services::serverId($this->params);

        if (!$serverId) {
            return 'Error: Server ID is missing.';
        }

        if (Settings::get('terminate_cleanup', 'on') === 'on') {
            $owned = new Owned($this->client, $this->serviceId(), $serverId);
            $errors = $owned->destroyAll();
            $remaining = $owned->remaining();

            if ($errors || $remaining) {
                Env::log('TerminateAccount/Cleanup', $this->serviceId(), ['errors' => $errors, 'remaining' => $remaining]);
                $this->retryTerminateLater($serverId);

                return 'Error: cleanup incomplete, server kept. ' . implode('; ', array_merge($errors, $remaining));
            }
        }

        $response = $this->client->request('DELETE', "servers/{$serverId}");

        if (!$response['success'] && $response['code'] !== 404) {
            $this->retryTerminateLater($serverId);

            return 'Error: ' . $response['message'];
        }

        Tracker::untrackService($this->serviceId());
        Services::clearServerId($this->params);

        return 'success';
    }

    /**
     * A failed terminate keeps the WHMCS service; the worker keeps trying so a
     * transient lock or outage does not need an admin to click again.
     */
    private function retryTerminateLater(int $serverId): void
    {
        Queue::enqueue($this->serviceId(), 'terminate', ['params' => self::jobParams($this->params, $serverId)]);
    }

    /**
     * Upgrade / downgrade the plan, then bring add-ons in line.
     */
    public function changePlan(): string
    {
        $options = ConfigOptions::resolve($this->params);
        $server = $this->server();

        if (!$server) {
            return 'Error: Server ID is missing.';
        }

        if (($server['server_type']['name'] ?? '') === $options['type']) {
            $this->reconcileAddons($options);

            return 'success';
        }

        // Refuse before anything is powered off: a disk upgrade is irreversible,
        // so a plan smaller than the server's disk can never be applied.
        $location = $server['location']['name'] ?? $options['location'];
        $target = null;

        foreach ($this->catalog->serverTypes($location) as $type) {
            if ($type['name'] === $options['type']) {
                $target = $type;
            }
        }

        if (!$target && $this->catalog->typeAvailable($options['type'], $location) === false) {
            return "Error: server type {$options['type']} is not available in {$location}.";
        }
        // Catalogue unreachable: Hetzner itself still validates the request.

        $currentDisk = (int) ($server['primary_disk_size'] ?? ($server['server_type']['disk'] ?? 0));
        $targetDisk = $target ? (int) $target['disk'] : 0;

        if ($target && $targetDisk < $currentDisk) {
            return "Error: {$options['type']} has a {$targetDisk} GB disk but this server's disk is already "
                . "{$currentDisk} GB (disk upgrades cannot be undone), so it cannot move to that plan.";
        }

        $result = $this->changeType($options['type'], $targetDisk > $currentDisk);

        if (!$result->success) {
            return 'Error: ' . $result->message;
        }

        $this->reconcileAddons($options);

        return 'success';
    }

    /** Power off, change type, and always restore the original power state. */
    public function changeType(string $type, bool $upgradeDisk = false): Result
    {
        $serverId = Services::serverId($this->params);

        if (!$serverId) {
            return Result::fail(Env::t('server_missing'));
        }

        if ($type === '') {
            return Result::fail('No server type selected.');
        }

        $wasRunning = ($this->server()['status'] ?? '') === 'running';

        if ($wasRunning) {
            $off = $this->action($serverId, 'poweroff');
            if (!$off['success']) {
                return Result::fail((string) $off['message']);
            }
            if (!$this->client->waitAction($off['data']['action']['id'] ?? null, 90)) {
                // Unknown state: leave the server as the customer had it.
                $this->action($serverId, 'poweron');

                return Result::fail('The server did not power off in time; the plan was not changed.');
            }
        }

        $response = $this->action($serverId, 'change_type', [
            'server_type' => $type,
            'upgrade_disk' => $upgradeDisk,
        ]);

        $error = null;

        if (!$response['success']) {
            $error = (string) $response['message'];
        } elseif (!$this->client->waitAction($response['data']['action']['id'] ?? null, 300)) {
            $error = 'Hetzner did not confirm the plan change.';
        }

        if ($wasRunning) {
            $this->action($serverId, 'poweron');
        }

        return $error === null ? Result::ok(Env::t('change_package_done')) : Result::fail($error);
    }

    /**
     * Bring backups and floating IP count in line with the product options.
     *
     * @param array<string,mixed> $options
     */
    public function reconcileAddons(array $options): void
    {
        $server = $this->server();

        if (!$server) {
            return;
        }

        $serverId = (int) $server['id'];
        $backupsOn = !empty($server['backup_window']);

        if ($options['backups'] && !$backupsOn) {
            $this->action($serverId, 'enable_backup');
        } elseif (!$options['backups'] && $backupsOn) {
            $this->action($serverId, 'disable_backup');
        }

        (new FloatingIps($this->client, $this->params))
            ->reconcile($options, new Owned($this->client, $this->serviceId(), $serverId));
    }

    /** @return array<string,mixed>|null */
    private function server(): ?array
    {
        $serverId = Services::serverId($this->params);

        if (!$serverId) {
            return null;
        }

        $response = $this->client->request('GET', "servers/{$serverId}");

        return $response['success'] ? ($response['data']['server'] ?? null) : null;
    }

    /**
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    private function action(int $serverId, string $action, array $body = []): array
    {
        return $this->client->request('POST', "servers/{$serverId}/actions/{$action}", $body ?: new \stdClass());
    }
}
