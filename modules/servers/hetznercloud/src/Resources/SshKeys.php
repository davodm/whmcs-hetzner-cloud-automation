<?php

declare(strict_types=1);

namespace LastWall\HetznerCloud\Resources;

use LastWall\HetznerCloud\Api\Client;
use LastWall\HetznerCloud\Support\Env;
use LastWall\HetznerCloud\Support\Result;
use LastWall\HetznerCloud\Whmcs\Services;

/** SSH keys owned by one service. */
final class SshKeys
{
    /** @param array<string,mixed> $params WHMCS module params */
    public function __construct(private readonly Client $client, private readonly array $params)
    {
    }

    public function list(): Result
    {
        $result = $this->client->collection('ssh_keys', 'ssh_keys', [
            'label_selector' => Tracker::selector((int) ($this->params['serviceid'] ?? 0)),
        ]);

        if (!$result['success']) {
            return Result::fail((string) $result['message']);
        }

        $keys = [];
        foreach ($result['items'] as $key) {
            $keys[] = [
                'id' => $key['id'],
                'name' => $key['name'],
                'fingerprint' => $key['fingerprint'],
                'public_key' => $key['public_key'],
                'created' => $key['created'] ?? '',
            ];
        }

        Tracker::sync((int) ($this->params['serviceid'] ?? 0), 'ssh_key', array_map(
            static fn (array $k): array => ['id' => $k['id'], 'name' => $k['name']],
            $keys
        ));

        return Result::ok('', $keys);
    }

    public function delete(int|string $id): Result
    {
        $owned = new Owned($this->client, (int) ($this->params['serviceid'] ?? 0), Services::serverId($this->params));

        if (!$owned->owns('ssh_keys', $id)) {
            return Result::fail(Env::t('feature_disabled'));
        }

        $response = $this->client->request('DELETE', "ssh_keys/{$id}");

        if (!$response['success']) {
            return Result::fail((string) $response['message']);
        }

        Tracker::untrack('ssh_key', $id);

        return Result::ok(Env::t('success'));
    }

    public function create(string $name, string $publicKey): Result
    {
        $publicKey = trim((string) preg_replace('/\s+/', ' ', $publicKey));
        $serviceId = (int) ($this->params['serviceid'] ?? 0);

        if (!preg_match('/^(ssh-rsa|ssh-ed25519|ecdsa-sha2-nistp(256|384|521)|sk-ssh-ed25519@openssh\.com|sk-ecdsa-sha2-nistp256@openssh\.com)\s+[A-Za-z0-9+\/=]+/', $publicKey)) {
            return Result::fail('That does not look like an OpenSSH public key.');
        }

        $response = $this->client->request('POST', 'ssh_keys', [
            'name' => Volumes::safeName($name, 'key-' . $serviceId) . '-' . substr(md5($publicKey), 0, 6),
            'public_key' => $publicKey,
            'labels' => Tracker::labels($this->params),
        ]);

        if (!$response['success']) {
            return Result::fail((string) $response['message']);
        }

        $key = $response['data']['ssh_key'] ?? [];

        if (!empty($key['id'])) {
            Tracker::track($serviceId, 'ssh_key', $key['id'], $key['name'] ?? '');
        }

        return Result::ok(Env::t('success'), $key);
    }

    /** Create a key from the customer's order field, if present. */
    public function importFromOrder(): ?int
    {
        $publicKey = '';

        foreach (['ssh_key', 'sshkey', 'SSH Key', 'ssh key', 'SSH Public Key'] as $field) {
            if (!empty($this->params['customfields'][$field])) {
                $publicKey = trim((string) $this->params['customfields'][$field]);
                break;
            }
        }

        if ($publicKey === '' && !empty($this->params['configoptions']['SSH Key'])) {
            $publicKey = trim((string) $this->params['configoptions']['SSH Key']);
        }

        if ($publicKey === '') {
            return null;
        }

        $result = $this->create('whmcs-' . ($this->params['serviceid'] ?? 0), $publicKey);

        return $result->success ? (int) ($result->data['id'] ?? 0) ?: null : null;
    }
}
