<?php

declare(strict_types=1);

namespace LastWall\HetznerCloud\Features;

use LastWall\HetznerCloud\Catalog\Catalog;
use LastWall\HetznerCloud\Resources\SshKeys;
use LastWall\HetznerCloud\Support\Result;
use LastWall\HetznerCloud\Support\Env;
use LastWall\HetznerCloud\Whmcs\Services;

/** Power, rebuild, rescue, reverse DNS, root password and console of the service's server. */
final class ServerOps extends Feature
{
    private const POWER = ['poweron', 'poweroff', 'shutdown', 'reboot', 'reset'];

    /** @return array<string,mixed>|null */
    public function server(): ?array
    {
        $serverId = $this->serverId();

        if (!$serverId) {
            return null;
        }

        $response = $this->client->request('GET', "servers/{$serverId}");

        return $response['success'] && !empty($response['data']['server']) ? (array) $response['data']['server'] : null;
    }

    /** poweron | poweroff | shutdown | reboot | reset */
    public function power(string $action): Result
    {
        if (!in_array($action, self::POWER, true)) {
            return Result::fail('Unsupported power action.');
        }

        if (!$this->serverId()) {
            return $this->noServer();
        }

        $response = $this->client->serverAction($this->serverId(), $action);

        return $this->done($response, null, $response['data']);
    }

    /** Reset the root password and store it back on the WHMCS service. */
    public function resetRootPassword(): Result
    {
        if (!$this->serverId()) {
            return $this->noServer();
        }

        $response = $this->client->serverAction($this->serverId(), 'reset_password');

        if (!$response['success']) {
            return Result::fail($response['message']);
        }

        $password = (string) ($response['data']['root_password'] ?? '');

        if ($password !== '') {
            Services::saveRootPassword($this->serviceId(), $password, 'ResetPassword/Save');
        }

        return Result::ok(Env::t('password_reset_done'), ['password' => $password]);
    }

    /** Rebuild from a public catalogue image (id or name). Snapshots and backups go through `Images::restore`. */
    public function rebuild(string $image): Result
    {
        if ($image === '' || !$this->inCatalogue($image)) {
            return Result::fail(Env::t('select_os'));
        }

        return $this->rebuildFrom($image);
    }

    /** Rebuild from any image the caller has already authorised: a catalogue image or an owned snapshot/backup id. */
    public function rebuildFrom(string $image): Result
    {
        $serverId = $this->serverId();

        if (!$serverId) {
            return $this->noServer();
        }

        if ($image === '') {
            return Result::fail(Env::t('select_os'));
        }

        // A mounted ISO takes boot priority and would boot the installer instead of the fresh image.
        if (!empty($this->server()['iso'])) {
            $detach = $this->client->serverAction($serverId, 'detach_iso');

            if ($detach['success'] && !empty($detach['data']['action']['id'])) {
                $this->client->waitAction($detach['data']['action']['id'], 30);
            }
        }

        $response = $this->client->serverAction($serverId, 'rebuild', ['image' => $image]);

        if (!$response['success']) {
            return Result::fail($response['message']);
        }

        $password = (string) ($response['data']['root_password'] ?? '');

        if ($password !== '') {
            Services::saveRootPassword($this->serviceId(), $password, 'Rebuild/Save');
        }

        return Result::ok(Env::t('rebuild_started'), ['password' => $password]);
    }

    private function inCatalogue(string $image): bool
    {
        foreach ((new Catalog($this->client))->images() as $entry) {
            if ((string) $entry['id'] === $image || (string) $entry['name'] === $image) {
                return true;
            }
        }

        return false;
    }

    public function rescue(bool $enable, string $type = 'linux64'): Result
    {
        $serverId = $this->serverId();

        if (!$serverId) {
            return $this->noServer();
        }

        if (!$enable) {
            return $this->done($this->client->serverAction($serverId, 'disable_rescue'));
        }

        $body = ['type' => in_array($type, ['linux64', 'linux32'], true) ? $type : 'linux64'];

        // Deploy any SSH keys the customer stored, so rescue is key-accessible too.
        $keys = (new SshKeys($this->client, $this->params))->list();

        if ($keys->success && $keys->data) {
            $body['ssh_keys'] = array_column((array) $keys->data, 'id');
        }

        $response = $this->client->serverAction($serverId, 'enable_rescue', $body);

        return $response['success']
            ? Result::ok(Env::t('rescue_reboot_hint'), ['password' => $response['data']['root_password'] ?? ''])
            : Result::fail($response['message']);
    }

    /** Reverse DNS for a server IP; an empty hostname resets it. */
    public function setRdns(string $ip, string $hostname): Result
    {
        $serverId = $this->serverId();

        if (!$serverId) {
            return $this->noServer();
        }

        return $this->done(
            $this->client->serverAction($serverId, 'change_dns_ptr', ['ip' => $ip, 'dns_ptr' => $hostname !== '' ? $hostname : null]),
            Env::t('rdns_saved')
        );
    }

    /** Request a noVNC session and return the local console path. */
    public function console(): Result
    {
        $serverId = $this->serverId();

        if (!$serverId) {
            return $this->noServer();
        }

        $response = $this->client->serverAction($serverId, 'request_console');

        if (!$response['success']) {
            return Result::fail($response['message']);
        }

        $wss = $response['data']['wss_url'] ?? '';
        $password = $response['data']['password'] ?? '';

        if (!$wss || !$password) {
            return Result::fail('Hetzner did not return a console session.');
        }

        // The credentials stay server-side; the browser only gets a service id.
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $_SESSION['hetznercloud_console'][$this->serviceId()] = [
            'host' => $wss,
            'password' => $password,
            'name' => ($this->params['domain'] ?? '') ?: ('server-' . $serverId),
            'expires' => time() + 600,
        ];

        // Relative to the module directory: the caller prefixes it for client area or /admin/.
        return Result::ok('', ['path' => 'console.php?service=' . $this->serviceId()]);
    }
}
