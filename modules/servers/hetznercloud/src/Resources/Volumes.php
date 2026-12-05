<?php

declare(strict_types=1);

namespace LastWall\HetznerCloud\Resources;

use LastWall\HetznerCloud\Api\Client;
use LastWall\HetznerCloud\Support\Env;
use LastWall\HetznerCloud\Support\Result;
use LastWall\HetznerCloud\Whmcs\ConfigOptions;
use LastWall\HetznerCloud\Whmcs\Services;

/** Volumes owned by one service. */
final class Volumes
{
    /** @param array<string,mixed> $params WHMCS module params */
    public function __construct(private readonly Client $client, private readonly array $params)
    {
    }

    public function list(): Result
    {
        $serviceId = (int) ($this->params['serviceid'] ?? 0);
        $result = $this->client->collection('volumes', 'volumes', ['label_selector' => Tracker::selector($serviceId)]);

        if (!$result['success']) {
            return Result::fail((string) $result['message']);
        }

        $volumes = [];
        foreach ($result['items'] as $volume) {
            $volumes[] = [
                'id' => $volume['id'],
                'name' => $volume['name'],
                'size' => $volume['size'],
                'format' => $volume['format'] ?? '',
                'linux_device' => $volume['linux_device'] ?? '',
                'server' => $volume['server'] ?? null,
                'location' => $volume['location']['name'] ?? '',
            ];
        }

        Tracker::sync($serviceId, 'volume', array_map(
            static fn (array $v): array => ['id' => $v['id'], 'name' => $v['name']],
            $volumes
        ));

        return Result::ok('', $volumes);
    }

    public function create(int $size, string $format = 'ext4', bool $automount = false): Result
    {
        $serverId = Services::serverId($this->params);
        $serviceId = (int) ($this->params['serviceid'] ?? 0);

        $body = [
            'name' => self::safeName('vol-' . $serviceId . '-' . substr(md5(uniqid('', true)), 0, 6), 'volume'),
            'size' => max(10, $size),
            'labels' => Tracker::labels($this->params),
        ];

        if (in_array($format, ['ext4', 'xfs'], true)) {
            $body['format'] = $format;
        }

        if ($serverId) {
            $body['server'] = $serverId;
            $body['automount'] = $automount;
        } else {
            $body['location'] = ConfigOptions::resolve($this->params)['location'];
        }

        $response = $this->client->request('POST', 'volumes', $body);

        if (!$response['success']) {
            return Result::fail((string) $response['message']);
        }

        $volume = $response['data']['volume'] ?? [];

        if (!empty($volume['id'])) {
            Tracker::track($serviceId, 'volume', $volume['id'], $volume['name'] ?? '');
        }

        return Result::ok(Env::t('success'), $volume);
    }

    /** Hetzner names must be RFC1123-ish. */
    public static function safeName(string $name, string $fallback): string
    {
        $name = strtolower(trim($name));
        $name = (string) preg_replace('/[^a-z0-9\-\.]/', '-', $name);
        $name = trim((string) preg_replace('/-+/', '-', $name), '-.');

        if ($name === '' || !preg_match('/^[a-z0-9]/', $name)) {
            return $fallback;
        }

        return substr($name, 0, 60);
    }
}
