<?php

declare(strict_types=1);

/**
 * Live Hetzner smoke test. Creates real, billable resources (a few cents) and
 * always removes them in `finally`.
 *
 *   php tests/smoke/live.php            # token from HETZNER_API_TOKEN or .env
 *
 * Safety: refuses to run when the project already has servers that are not
 * ours; everything it creates carries label whmcs_smoke=<run id>, and a final
 * sweep by that label must come back empty or the script exits non-zero.
 */

require __DIR__ . '/../../modules/servers/hetznercloud/src/autoload.php';

use LastWall\HetznerCloud\Api\Client;
use LastWall\HetznerCloud\Resources\Owned;

$token = getenv('HETZNER_API_TOKEN') ?: '';
if ($token === '' && is_file(__DIR__ . '/../../.env')) {
    foreach (file(__DIR__ . '/../../.env', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (str_starts_with($line, 'HETZNER_API_TOKEN=')) {
            $token = trim(substr($line, 18), " \"'");
        }
    }
}
if ($token === '') {
    fwrite(STDERR, "HETZNER_API_TOKEN missing\n");
    exit(2);
}

$client = new Client($token, 30);
$run = bin2hex(random_bytes(3));
$serviceId = random_int(900000, 999999); // numeric: Owned selects by whmcs_service==<int>
$labels = ['whmcs' => 'true', 'whmcs_service' => (string) $serviceId, 'whmcs_smoke' => $run];
$location = 'fsn1';
$type = 'cx23';
$results = [];
$serverIds = [];

/** Run one step, record pass/fail, never abort the run. */
function step(string $name, callable $fn): mixed
{
    global $results;
    try {
        $value = $fn();
        $results[$name] = true;
        echo "  ok   {$name}\n";

        return $value;
    } catch (Throwable $e) {
        $results[$name] = false;
        echo "  FAIL {$name}: {$e->getMessage()}\n";

        return null;
    }
}

/** @param array{success:bool,message:string,data:array<mixed>,code?:int,error_code?:string} $r */
function must(array $r): array
{
    if (!$r['success']) {
        throw new RuntimeException($r['message'] . ' [' . ($r['code'] ?? '?') . ' ' . ($r['error_code'] ?? '') . ']');
    }

    return $r['data'];
}

/** Call, then wait for the action (or the actions list) to finish. */
function act(Client $c, string $method, string $path, mixed $body = null, int $timeout = 180): array
{
    $data = must($c->request($method, $path, $body));
    $ids = [];
    if (isset($data['action']['id'])) {
        $ids[] = $data['action']['id'];
    }
    foreach ($data['actions'] ?? [] as $a) {
        $ids[] = $a['id'];
    }
    foreach ($ids as $id) {
        if (!$c->waitAction($id, $timeout)) {
            throw new RuntimeException("action {$id} did not succeed ({$method} {$path})");
        }
    }

    return $data;
}

function createServer(Client $c, array $body): int
{
    $data = must($c->request('POST', 'servers', $body));
    $id = (int) $data['server']['id'];
    $c->waitAction($data['action']['id'] ?? null, 180);
    foreach ($data['next_actions'] ?? [] as $a) {
        $c->waitAction($a['id'], 180);
    }

    return $id;
}

function sweep(Client $c, string $run): array
{
    $left = [];
    $selector = ['label_selector' => "whmcs_smoke=={$run}"];
    $kinds = ['servers' => 'servers', 'floating_ips' => 'floating_ips', 'primary_ips' => 'primary_ips', 'volumes' => 'volumes',
        'firewalls' => 'firewalls', 'networks' => 'networks', 'ssh_keys' => 'ssh_keys', 'images' => 'images'];
    foreach ($kinds as $path => $key) {
        $query = $selector + ($path === 'images' ? ['type' => 'snapshot'] : []);
        $found = $c->collection($path, $key, $query);
        if (!$found['success']) {
            $left[] = "{$path}: listing failed";
            continue;
        }
        foreach ($found['items'] as $item) {
            $left[] = "{$path} {$item['id']}";
        }
    }

    return $left;
}

// Preflight: only run in a project where every server is ours.
$existing = $client->collection('servers', 'servers');
if (!$existing['success']) {
    fwrite(STDERR, "Cannot list servers: {$existing['message']}\n");
    exit(2);
}
foreach ($existing['items'] as $s) {
    if (!isset($s['labels']['whmcs_smoke'])) {
        fwrite(STDERR, "Refusing to run: project already has server {$s['name']} (#{$s['id']}).\n");
        exit(2);
    }
}

echo "Smoke run {$run} (service {$serviceId}, {$type} @ {$location})\n";
$serverId = 0;

try {
    $serverId = (int) step('create server', function () use ($client, $labels, $type, $location, $run): int {
        return createServer($client, [
            'name' => "smoke-{$run}", 'server_type' => $type, 'image' => 'debian-12', 'location' => $location,
            'start_after_create' => true, 'labels' => $labels,
        ]);
    });
    if ($serverId) {
        $serverIds[] = $serverId;
    } else {
        throw new RuntimeException('no server, aborting remaining steps');
    }
    $sp = "servers/{$serverId}";

    step('power cycle', function () use ($client, $sp): void {
        act($client, 'POST', "{$sp}/actions/poweroff");
        act($client, 'POST', "{$sp}/actions/poweron");
        act($client, 'POST', "{$sp}/actions/reboot");
    });

    step('rescue enable + reset', function () use ($client, $sp): void {
        act($client, 'POST', "{$sp}/actions/enable_rescue", ['type' => 'linux64']);
        act($client, 'POST', "{$sp}/actions/reset");
        act($client, 'POST', "{$sp}/actions/disable_rescue");
    });

    step('iso attach/detach', function () use ($client, $sp): void {
        $isos = must($client->request('GET', 'isos', null, ['architecture' => 'x86', 'per_page' => 5]))['isos'];
        if (!$isos) {
            throw new RuntimeException('no ISOs offered');
        }
        act($client, 'POST', "{$sp}/actions/attach_iso", ['iso' => $isos[0]['name']]);
        act($client, 'POST', "{$sp}/actions/detach_iso");
    });

    step('snapshot create/delete', function () use ($client, $sp, $labels): void {
        $data = must($client->request('POST', "{$sp}/actions/create_image", ['type' => 'snapshot', 'description' => 'smoke', 'labels' => $labels]));
        $client->waitAction($data['action']['id'], 300);
        must($client->request('DELETE', 'images/' . $data['image']['id']));
    });

    step('rebuild', function () use ($client, $sp): void {
        act($client, 'POST', "{$sp}/actions/rebuild", ['image' => 'debian-12']);
    });

    step('firewall create/apply/remove/delete', function () use ($client, $sp, $labels, $serverId): void {
        $fw = must($client->request('POST', 'firewalls', ['name' => 'smoke-fw-' . $labels['whmcs_smoke'], 'labels' => $labels]))['firewall']['id'];
        act($client, 'POST', "firewalls/{$fw}/actions/apply_to_resources", ['apply_to' => [['type' => 'server', 'server' => ['id' => $serverId]]]]);
        act($client, 'POST', "firewalls/{$fw}/actions/remove_from_resources", ['remove_from' => [['type' => 'server', 'server' => ['id' => $serverId]]]]);
        must($client->request('DELETE', "firewalls/{$fw}"));
    });

    step('floating ip assign + owned delete', function () use ($client, $serverId, $labels, $serviceId): void {
        $fip = must($client->request('POST', 'floating_ips', ['type' => 'ipv4', 'server' => $serverId, 'labels' => $labels]));
        $client->waitAction($fip['action']['id'] ?? null, 60);
        $err = (new Owned($client, $serviceId, $serverId))->removeFloatingIp($fip['floating_ip']['id']);
        if ($err !== null) {
            throw new RuntimeException($err);
        }
    });

    step('change type (keep disk)', function () use ($client, $sp): void {
        act($client, 'POST', "{$sp}/actions/poweroff");
        // Hetzner can lack capacity for a given type at placement time (412 resource_unavailable); try the next.
        $last = '';
        foreach (['cx33', 'cx43', 'cpx22', 'cpx32'] as $target) {
            $r = $client->request('POST', "{$sp}/actions/change_type", ['server_type' => $target, 'upgrade_disk' => false]);
            if ($r['success']) {
                if (!$client->waitAction($r['data']['action']['id'], 180)) {
                    throw new RuntimeException("change_type to {$target} did not finish");
                }
                echo "       changed to {$target}\n";
                act($client, 'POST', "{$sp}/actions/poweron");

                return;
            }
            $last = "{$target}: {$r['message']}";
            if (($r['error_code'] ?? '') !== 'resource_unavailable') {
                break;
            }
        }
        act($client, 'POST', "{$sp}/actions/poweron");
        throw new RuntimeException($last);
    });

    step('suspend/unsuspend', function () use ($client, $sp): void {
        act($client, 'POST', "{$sp}/actions/poweroff");
        act($client, 'POST', "{$sp}/actions/poweron");
    });

    step('ipv6-only create', function () use ($client, $labels, $type, $location, $run, &$serverIds): void {
        $id = createServer($client, [
            'name' => "smoke6-{$run}", 'server_type' => $type, 'image' => 'debian-12', 'location' => $location,
            'start_after_create' => true, 'labels' => $labels, 'public_net' => ['enable_ipv4' => false, 'enable_ipv6' => true],
        ]);
        $serverIds[] = $id;
        $server = must($client->request('GET', "servers/{$id}"))['server'];
        if (!empty($server['public_net']['ipv4']) || empty($server['public_net']['ipv6']['ip'])) {
            throw new RuntimeException('expected IPv6 only');
        }
    });
} catch (Throwable $e) {
    echo "  abort: {$e->getMessage()}\n";
    $results['run completed'] = false;
} finally {
    echo "Teardown\n";

    // Same code path TerminateAccount uses: extras first, servers last.
    $owned = new Owned($client, $serviceId, $serverId ?: null);
    $errors = $owned->destroyAll();
    foreach (array_reverse($serverIds) as $id) {
        $r = $client->request('DELETE', "servers/{$id}");
        if (!$r['success'] && $r['code'] !== 404) {
            $errors[] = "server {$id}: {$r['message']}";
        }
    }

    // Orphan sweep: nothing with our label may survive, whatever failed above.
    $left = [];
    for ($i = 0; $i < 6; $i++) {
        $left = sweep($client, $run);
        if (!$left) {
            break;
        }
        sleep(5);
    }
    $results['terminate cleanup'] = !$errors;
    $results['no leaked resources'] = !$left;
    echo '  ' . ($errors ? 'FAIL cleanup: ' . implode('; ', $errors) : 'ok   cleanup') . "\n";
    echo '  ' . ($left ? 'FAIL leaked: ' . implode(', ', $left) : 'ok   no leaked resources') . "\n";
}

$failed = array_keys(array_filter($results, static fn (bool $ok): bool => !$ok));
echo $failed ? 'FAILED: ' . implode(', ', $failed) . "\n" : "ALL PASSED\n";
exit($failed ? 1 : 0);
