<?php

declare(strict_types=1);

namespace LastWall\HetznerCloud\Features;

use LastWall\HetznerCloud\Catalog\Catalog;
use LastWall\HetznerCloud\Resources\Tracker;
use LastWall\HetznerCloud\Support\Env;
use LastWall\HetznerCloud\Support\Result;
use LastWall\HetznerCloud\Whmcs\ConfigOptions;

/** Snapshots, backups and ISOs of the service's server. */
final class Images extends Feature
{
    /** @param string $type snapshot|backup */
    public function list(string $type): Result
    {
        $serverId = $this->serverId();
        $query = ['type' => $type, 'sort' => 'created:desc'];

        if ($type === 'backup') {
            if (!$serverId) {
                return Result::ok('', []);
            }

            $query['bound_to'] = $serverId;
        } else {
            $query['label_selector'] = Tracker::selector($this->serviceId());
        }

        $result = $this->client->collection('images', 'images', $query);

        if (!$result['success']) {
            return Result::fail($result['message']);
        }

        $images = [];
        foreach ($result['items'] as $image) {
            $images[] = [
                'id' => $image['id'],
                'description' => $image['description'] ?: ('#' . $image['id']),
                'type' => $image['type'],
                'status' => $image['status'],
                'created' => $image['created'] ?? '',
                'size' => round((float) ($image['image_size'] ?? 0), 2),
                'disk_size' => $image['disk_size'] ?? 0,
                'protected' => !empty($image['protection']['delete']),
            ];
        }

        if ($type === 'snapshot') {
            Tracker::sync($this->serviceId(), 'snapshot', array_map(
                static fn (array $i): array => ['id' => $i['id'], 'name' => $i['description']],
                $images
            ));
        }

        return Result::ok('', $images);
    }

    /** Take a snapshot, honouring the product's snapshot limit. */
    public function createSnapshot(string $description = ''): Result
    {
        $serverId = $this->serverId();
        $limit = ConfigOptions::resolve($this->params)['snapshot_limit'];

        if (!$serverId) {
            return $this->noServer();
        }

        $existing = $this->list('snapshot');

        if ($limit > 0 && $existing->success && count((array) $existing->data) >= $limit) {
            return Result::fail(Env::t('limit_reached', ['limit' => $limit]));
        }

        if ($limit <= 0) {
            return $this->refused();
        }

        $description = trim($description) !== '' ? trim($description) : ('snapshot-' . date('Y-m-d-His'));

        $response = $this->client->serverAction($serverId, 'create_image', [
            'description' => mb_substr($description, 0, 100),
            'type' => 'snapshot',
            'labels' => Tracker::labels($this->params),
        ]);

        if (!$response['success']) {
            return Result::fail($response['message']);
        }

        $image = (array) ($response['data']['image'] ?? []);

        if (!empty($image['id'])) {
            Tracker::track($this->serviceId(), 'snapshot', $image['id'], $description);
        }

        return Result::ok(Env::t('success'), $image);
    }

    /** Delete a snapshot owned by this service. */
    public function delete(int|string $imageId): Result
    {
        if (!$this->owned()->owns('images', $imageId)) {
            return $this->refused();
        }

        $response = $this->client->request('DELETE', "images/{$imageId}");

        if (!$response['success']) {
            return Result::fail($response['message']);
        }

        Tracker::untrack('snapshot', $imageId);

        return Result::ok(Env::t('success'));
    }

    /** Restore a snapshot or backup onto the server (a rebuild from that image). */
    public function restore(int|string $imageId): Result
    {
        $serverId = $this->serverId();

        if (!$serverId) {
            return $this->noServer();
        }

        $response = $this->client->request('GET', "images/{$imageId}");

        if (!$response['success']) {
            return Result::fail($response['message']);
        }

        $image = (array) ($response['data']['image'] ?? []);
        $labelService = (int) ($image['labels']['whmcs_service'] ?? 0);

        if ((int) ($image['bound_to'] ?? 0) !== $serverId && $labelService !== ($this->serviceId() ?: -1)) {
            return $this->refused();
        }

        return (new ServerOps($this->client, $this->params))->rebuildFrom((string) $imageId);
    }

    public function backups(bool $enable): Result
    {
        $serverId = $this->serverId();

        if (!$serverId) {
            return $this->noServer();
        }

        return $this->done(
            $this->client->serverAction($serverId, $enable ? 'enable_backup' : 'disable_backup'),
            Env::t($enable ? 'backups_enabled' : 'backups_disabled')
        );
    }

    public function attachIso(string $iso): Result
    {
        $serverId = $this->serverId();

        if (!$serverId) {
            return $this->noServer();
        }

        if ($iso === '') {
            return Result::fail('No ISO selected.');
        }

        // ISOs are architecture specific; Hetzner would accept a mismatch and leave an unbootable disc.
        $architecture = (new ServerOps($this->client, $this->params))->server()['server_type']['architecture'] ?? null;

        // Public ISOs only: a private ISO in a shared project may belong to another customer.
        $match = null;

        foreach ((new Catalog($this->client))->isos() as $candidate) {
            if ($candidate['type'] === 'public' && in_array($iso, [$candidate['name'], (string) $candidate['id']], true)) {
                $match = $candidate;
                break;
            }
        }

        if ($match === null) {
            return Result::fail('No ISO selected.');
        }

        if ($match['architecture'] && $architecture && $match['architecture'] !== $architecture) {
            return Result::fail(Env::t('iso_arch_mismatch'));
        }

        // Hetzner detaches a previously mounted ISO by itself.
        return $this->done($this->client->serverAction($serverId, 'attach_iso', ['iso' => $iso]), Env::t('iso_mounted_notice'));
    }

    public function detachIso(): Result
    {
        $serverId = $this->serverId();

        return $serverId ? $this->done($this->client->serverAction($serverId, 'detach_iso')) : $this->noServer();
    }
}
