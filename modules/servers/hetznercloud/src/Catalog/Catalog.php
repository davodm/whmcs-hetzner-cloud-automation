<?php

declare(strict_types=1);

namespace LastWall\HetznerCloud\Catalog;

use LastWall\HetznerCloud\Api\Client;

/**
 * Hetzner reference data: server types, locations, images, ISOs and pricing.
 * Prices are Hetzner net EUR per month (WHMCS adds its own tax).
 */
final class Catalog
{
    public function __construct(private readonly Client $client)
    {
    }

    /**
     * Names of the locations a server type can still be ordered in.
     *
     * Hetzner lists each location with its own `deprecation`; a location whose
     * `unavailable_after` has passed is dropped. Falls back to the priced
     * locations when the API gives no per-location list.
     *
     * @param array<string,mixed> $type
     * @param list<string> $pricedLocations
     * @return list<string>
     */
    public static function typeLocations(array $type, array $pricedLocations): array
    {
        if (empty($type['locations']) || !is_array($type['locations'])) {
            return $pricedLocations;
        }

        $names = [];
        foreach ($type['locations'] as $entry) {
            $until = $entry['deprecation']['unavailable_after'] ?? null;
            if ($until && strtotime($until) <= time()) {
                continue;
            }
            if (!empty($entry['name'])) {
                $names[] = $entry['name'];
            }
        }

        return $names;
    }

    /**
     * Whether a server type can be ordered in a location. Null when the
     * catalogue could not be loaded, so an API outage never blocks provisioning.
     */
    public function typeAvailable(string $type, string $location): ?bool
    {
        if (!$this->serverTypes()) {
            return null;
        }

        foreach ($this->serverTypes($location) as $candidate) {
            if ($candidate['name'] === $type) {
                return true;
            }
        }

        return false;
    }

    /**
     * All non-deprecated server types, sorted by price.
     *
     * Given a $location only plans sold there are returned and 'price' is that
     * location's price; otherwise 'price' is the cheapest location's. Every
     * entry also carries 'prices' (location => net monthly) and 'locations'.
     *
     * @return list<array<string,mixed>>
     */
    public function serverTypes(?string $location = null): array
    {
        $all = Cache::remember('server_types', 86400, function (): array {
            $result = $this->client->collection('server_types', 'server_types');

            if (!$result['success']) {
                return [];
            }

            $types = [];
            foreach ($result['items'] as $type) {
                if (!empty($type['deprecated']) || !empty($type['deprecation'])) {
                    continue;
                }

                $prices = [];
                foreach ((array) ($type['prices'] ?? []) as $entry) {
                    $monthly = (float) ($entry['price_monthly']['net'] ?? 0);
                    if ($monthly > 0 && !empty($entry['location'])) {
                        $prices[$entry['location']] = $monthly;
                    }
                }

                $types[] = [
                    'id' => $type['id'],
                    'name' => $type['name'],
                    'description' => $type['description'] ?? $type['name'],
                    'cores' => $type['cores'] ?? 0,
                    'memory' => $type['memory'] ?? 0,
                    'disk' => $type['disk'] ?? 0,
                    'cpu_type' => $type['cpu_type'] ?? '',
                    'architecture' => $type['architecture'] ?? 'x86',
                    'price' => $prices ? min($prices) : 0.0,
                    'prices' => $prices,
                    'locations' => self::typeLocations($type, array_map('strval', array_keys($prices))),
                ];
            }

            return $types;
        });

        if ($location !== null && $location !== '') {
            $all = array_values(array_filter(array_map(static function (array $type) use ($location) {
                if (!in_array($location, $type['locations'], true)) {
                    return null;
                }
                $type['price'] = $type['prices'][$location] ?? $type['price'];

                return $type;
            }, $all)));
        }

        usort($all, static fn (array $a, array $b): int => $a['price'] <=> $b['price']);

        return $all;
    }

    /**
     * Net monthly price of a server type in a location, null when unknown.
     */
    public function price(string $type, string $location): ?float
    {
        foreach ($this->serverTypes() as $candidate) {
            if ($candidate['name'] === $type) {
                return $candidate['prices'][$location] ?? null;
            }
        }

        return null;
    }

    /** @return list<array<string,mixed>> */
    public function locations(): array
    {
        return array_values(Cache::remember('locations', 86400, function (): array {
            $result = $this->client->collection('locations', 'locations');

            if (!$result['success']) {
                return [];
            }

            $locations = [];
            foreach ($result['items'] as $location) {
                $locations[] = [
                    'id' => $location['id'],
                    'name' => $location['name'],
                    'description' => $location['description'] ?? $location['name'],
                    'city' => $location['city'] ?? '',
                    'country' => $location['country'] ?? '',
                    'network_zone' => $location['network_zone'] ?? '',
                ];
            }

            return $locations;
        }));
    }

    /**
     * Public OS / app images.
     *
     * @return list<array<string,mixed>>
     */
    public function images(): array
    {
        return array_values(Cache::remember('images', 43200, function (): array {
            $images = [];

            foreach (['system', 'app'] as $type) {
                $result = $this->client->collection('images', 'images', [
                    'type' => $type,
                    'status' => 'available',
                    'include_deprecated' => 'false',
                    'sort' => 'name:asc',
                ]);

                if (!$result['success']) {
                    continue;
                }

                foreach ($result['items'] as $image) {
                    if (!empty($image['deprecated']) || !empty($image['deprecation'])) {
                        continue;
                    }

                    $images[] = [
                        'id' => $image['id'],
                        'name' => $image['name'] ?: (string) $image['id'],
                        'description' => $image['description'] ?? $image['name'],
                        'type' => $image['type'],
                        'os_flavor' => $image['os_flavor'] ?? '',
                        'os_version' => $image['os_version'] ?? '',
                        'architecture' => $image['architecture'] ?? 'x86',
                        'rapid_deploy' => !empty($image['rapid_deploy']),
                    ];
                }
            }

            return $images;
        }));
    }

    /**
     * Bootable ISO images.
     *
     * @return list<array<string,mixed>>
     */
    public function isos(): array
    {
        return array_values(Cache::remember('isos', 86400, function (): array {
            $result = $this->client->collection('isos', 'isos');

            if (!$result['success']) {
                return [];
            }

            $isos = [];
            foreach ($result['items'] as $iso) {
                $isos[] = [
                    'id' => $iso['id'],
                    'name' => $iso['name'] ?: (string) $iso['id'],
                    'description' => $iso['description'] ?? '',
                    'type' => $iso['type'] ?? 'public',
                    'architecture' => $iso['architecture'] ?? null,
                ];
            }

            usort($isos, static fn (array $a, array $b): int => strcasecmp($a['description'], $b['description']));

            return $isos;
        }));
    }

    /**
     * Raw /pricing block (floating IP, primary IP, volume and backup prices).
     *
     * @return array<string,mixed>
     */
    public function pricing(): array
    {
        return Cache::remember('pricing', 86400, function (): array {
            $response = $this->client->request('GET', 'pricing');

            return $response['success'] ? (array) ($response['data']['pricing'] ?? []) : [];
        });
    }
}
