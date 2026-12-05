<?php

declare(strict_types=1);

namespace LastWall\HetznerCloud\Features;

use LastWall\HetznerCloud\Support\Env;
use LastWall\HetznerCloud\Support\Result;

/** Task history, metric charts and traffic counters of the service's server. */
final class Metrics extends Feature
{
    public function history(int $limit = 40): Result
    {
        $serverId = $this->serverId();

        if (!$serverId) {
            return $this->noServer();
        }

        $response = $this->client->request('GET', "servers/{$serverId}/actions", null, [
            'sort' => 'started:desc',
            'per_page' => min(50, max(1, $limit)),
        ]);

        if (!$response['success']) {
            return Result::fail($response['message']);
        }

        $actions = [];
        foreach ((array) ($response['data']['actions'] ?? []) as $action) {
            $actions[] = [
                'id' => $action['id'],
                'command' => $action['command'],
                'status' => $action['status'],
                'progress' => $action['progress'] ?? 0,
                'started' => $action['started'] ?? null,
                'finished' => $action['finished'] ?? null,
                'error' => $action['error']['message'] ?? '',
            ];
        }

        return Result::ok('', $actions);
    }

    /**
     * The full metric dashboard in one API call. Hetzner accepts a comma
     * separated type list, so CPU, disk and network arrive together. Each chart
     * carries exactly one unit and the series order fixes each series' colour.
     *
     * @param int $minutes window length (30 minutes to 30 days)
     */
    public function charts(int $minutes = 1440): Result
    {
        $serverId = $this->serverId();

        if (!$serverId) {
            return $this->noServer();
        }

        $minutes = max(30, min(43200, $minutes));
        $end = time();
        $start = $end - ($minutes * 60);

        $response = $this->client->request('GET', "servers/{$serverId}/metrics", null, [
            'type' => 'cpu,disk,network',
            'start' => gmdate('c', $start),
            'end' => gmdate('c', $end),
        ]);

        if (!$response['success']) {
            return Result::fail($response['message']);
        }

        $metrics = (array) ($response['data']['metrics'] ?? []);
        $series = (array) ($metrics['time_series'] ?? []);

        $points = static function (string $key) use ($series): array {
            $data = [];
            foreach ((array) ($series[$key]['values'] ?? []) as $point) {
                $data[] = ['x' => (int) round((float) $point[0]) * 1000, 'y' => round((float) $point[1], 3)];
            }

            return $data;
        };

        $inbound = Env::t('inbound');
        $outbound = Env::t('outbound');
        $read = Env::t('read');
        $write = Env::t('write');

        $definitions = [
            ['key' => 'cpu', 'title' => Env::t('cpu_usage'), 'unit' => 'percent',
                'series' => [[Env::t('cpu_usage'), 'cpu']]],
            ['key' => 'net_bandwidth', 'title' => Env::t('network_traffic'), 'unit' => 'bytes',
                'series' => [[$inbound, 'network.0.bandwidth.in'], [$outbound, 'network.0.bandwidth.out']]],
            ['key' => 'disk_bandwidth', 'title' => Env::t('disk_io'), 'unit' => 'bytes',
                'series' => [[$read, 'disk.0.bandwidth.read'], [$write, 'disk.0.bandwidth.write']]],
            ['key' => 'net_packets', 'title' => Env::t('network_packets'), 'unit' => 'pps',
                'series' => [[$inbound, 'network.0.pps.in'], [$outbound, 'network.0.pps.out']]],
            ['key' => 'disk_iops', 'title' => Env::t('disk_iops'), 'unit' => 'iops',
                'series' => [[$read, 'disk.0.iops.read'], [$write, 'disk.0.iops.write']]],
        ];

        $charts = [];
        foreach ($definitions as $definition) {
            $seriesOut = [];

            foreach ($definition['series'] as [$label, $key]) {
                $data = $points($key);

                if ($data) {
                    $seriesOut[] = ['label' => $label, 'data' => $data];
                }
            }

            if ($seriesOut) {
                $charts[] = ['key' => $definition['key'], 'title' => $definition['title'], 'unit' => $definition['unit'], 'series' => $seriesOut];
            }
        }

        return Result::ok('', [
            'charts' => $charts,
            'start' => $start,
            'end' => $end,
            'step' => (float) ($metrics['step'] ?? 0),
        ]);
    }

    /** Traffic counters from the server object. Hetzner only bills outgoing traffic. */
    public function bandwidth(): Result
    {
        $server = (new ServerOps($this->client, $this->params))->server();

        if (!$server) {
            return $this->noServer();
        }

        $included = (float) ($server['included_traffic'] ?? 0);
        $out = (float) ($server['outgoing_traffic'] ?? 0);
        $in = (float) ($server['ingoing_traffic'] ?? 0);
        $remaining = max(0, $included - $out);

        return Result::ok('', [
            'included' => $included,
            'included_h' => self::formatBytes($included),
            'outgoing' => $out,
            'outgoing_h' => self::formatBytes($out),
            'incoming' => $in,
            'incoming_h' => self::formatBytes($in),
            'used' => $out,
            'used_h' => self::formatBytes($out),
            'remaining' => $remaining,
            'remaining_h' => self::formatBytes($remaining),
            'percent' => $included > 0 ? min(100, round(($out / $included) * 100, 1)) : 0,
        ]);
    }

    public static function formatBytes(float|int|string $bytes, int $decimals = 2): string
    {
        $bytes = (float) $bytes;

        if ($bytes <= 0) {
            return '0 B';
        }

        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
        $power = min((int) floor(log($bytes, 1024)), count($units) - 1);

        return round($bytes / 1024 ** $power, $decimals) . ' ' . $units[$power];
    }
}
