<?php

declare(strict_types=1);

namespace LastWall\HetznerCloud\Api;

use LastWall\HetznerCloud\Support\Env;

/**
 * Hetzner Cloud HTTP client: auth, retry policy, error mapping, pagination and
 * action polling. Holds no WHMCS state; the transport and sleep are injectable
 * so tests never touch the network or wait.
 *
 * Retry policy: 429 is always retried (the request was refused, not run) and
 * honours Retry-After. 5xx and connection failures are retried for GET only,
 * because replaying a POST could create a second server.
 */
final class Client
{
    public const BASE_URL = 'https://api.hetzner.cloud/v1';
    public const MAX_RETRIES = 3;

    /** @var callable(string,string,string,mixed):array{raw:string,code:int,error:string,headers:array<string,string>} */
    private $transport;

    /** @var callable(int|float):void */
    private $sleep;

    /**
     * @param callable|null $transport fn(method, url, token, body): array{raw,code,error,headers}
     * @param callable|null $sleep     fn(seconds): void
     */
    public function __construct(
        private readonly string $token,
        private readonly int $timeout = 20,
        ?callable $transport = null,
        ?callable $sleep = null,
    ) {
        // Globals are read per call so tests can swap them after construction.
        $this->transport = $transport ?? function (string $m, string $u, string $t, mixed $b): array {
            $override = $GLOBALS['HETZNERCLOUD_TRANSPORT'] ?? null;

            return is_callable($override) ? $override($m, $u, $t, $b) : $this->curl($m, $u, $t, $b);
        };
        $this->sleep = $sleep ?? static function (int|float $seconds): void {
            $override = $GLOBALS['HETZNERCLOUD_SLEEP'] ?? null;

            if (is_callable($override)) {
                $override($seconds);

                return;
            }

            sleep((int) ceil($seconds));
        };
    }

    /**
     * @param mixed                $body  JSON body for write requests
     * @param array<string,mixed>  $query
     *
     * @return array{success:bool,code:int,data:array<mixed>,message:string,error_code?:string}
     */
    public function request(string $method, string $path, mixed $body = null, array $query = []): array
    {
        if ($this->token === '') {
            return [
                'success' => false,
                'code' => 0,
                'data' => [],
                'message' => 'Hetzner API token is not configured. Set the Access Hash on the server entry.',
            ];
        }

        $method = strtoupper($method);
        $url = self::BASE_URL . '/' . ltrim($path, '/');

        if ($query) {
            $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($query);
        }

        $attempt = 0;

        do {
            $sent = ($this->transport)($method, $url, $this->token, $body);
            $code = $sent['code'];
            $curlError = $sent['error'];

            $retryable = $code === 429
                || ($method === 'GET' && ($curlError !== '' || ($code >= 500 && $code <= 599)));

            if (!$retryable || $attempt >= self::MAX_RETRIES) {
                break;
            }

            ($this->sleep)(self::retryDelay($attempt, $sent['headers']));
            $attempt++;
        } while (true);

        if ($curlError !== '') {
            Env::log("{$method} {$path}", $body, ['curl_error' => $curlError]);

            return ['success' => false, 'code' => 0, 'data' => [], 'message' => 'Connection error: ' . $curlError];
        }

        $data = json_decode($sent['raw'], true);
        $data = is_array($data) ? $data : [];

        Env::log("{$method} {$path}", $body, $data + ['http_code' => $code]);

        if ($code >= 200 && $code < 300) {
            return ['success' => true, 'code' => $code, 'data' => $data, 'message' => ''];
        }

        return [
            'success' => false,
            'code' => $code,
            'error_code' => (string) ($data['error']['code'] ?? ''),
            'data' => $data,
            'message' => self::errorMessage($data, $code, $sent['raw']),
        ];
    }

    /**
     * Fire a server action.
     *
     * @param array<string,mixed> $body
     *
     * @return array{success:bool,code:int,data:array<mixed>,message:string,error_code?:string}
     */
    public function serverAction(int|string|null $serverId, string $action, array $body = []): array
    {
        if (!$serverId) {
            return ['success' => false, 'code' => 0, 'data' => [], 'message' => 'Server ID is missing.'];
        }

        return $this->request('POST', "servers/{$serverId}/actions/{$action}", $body ?: new \stdClass());
    }

    /**
     * GET a collection, following pagination.
     *
     * @param array<string,mixed> $query
     *
     * @return array{success:bool,items:array<int,mixed>,message:string}
     */
    public function collection(string $path, string $key, array $query = []): array
    {
        $items = [];
        $page = 1;

        do {
            $response = $this->request('GET', $path, null, $query + ['page' => $page, 'per_page' => 50]);

            if (!$response['success']) {
                return ['success' => false, 'items' => [], 'message' => $response['message']];
            }

            foreach ((array) ($response['data'][$key] ?? []) as $item) {
                $items[] = $item;
            }

            $next = $response['data']['meta']['pagination']['next_page'] ?? null;
            $page = (int) $next;
        } while ($next && $page <= 40);

        return ['success' => true, 'items' => $items, 'message' => ''];
    }

    /**
     * Block until an action finishes (or the timeout expires).
     *
     * @return bool true when the action reported success
     */
    public function waitAction(int|string|null $actionId, int $timeout = 60): bool
    {
        if (!$actionId) {
            return false;
        }

        $deadline = time() + $timeout;

        while (time() < $deadline) {
            $response = $this->request('GET', "actions/{$actionId}");

            if (!$response['success']) {
                return false;
            }

            $status = $response['data']['action']['status'] ?? 'running';

            if ($status === 'success') {
                return true;
            }
            if ($status === 'error') {
                return false;
            }

            ($this->sleep)(2);
        }

        return false;
    }

    /**
     * Seconds to wait before retry number $attempt (0-based). Capped so a
     * hostile or broken Retry-After cannot stall a web request.
     *
     * @param array<string,string> $headers
     */
    public static function retryDelay(int $attempt, array $headers = []): int
    {
        $after = (string) ($headers['retry-after'] ?? '');
        $delay = ctype_digit($after) ? (int) $after : 2 ** $attempt;

        return max(1, min(10, $delay));
    }

    /**
     * Turn a Hetzner error payload into a readable sentence.
     *
     * @param array<mixed> $data
     */
    public static function errorMessage(array $data, int $code, string $raw = ''): string
    {
        if (isset($data['error']['message'])) {
            $message = $data['error']['message'];

            if (!empty($data['error']['details']['fields'])) {
                $fields = [];
                foreach ($data['error']['details']['fields'] as $field) {
                    $fields[] = ($field['name'] ?? '?') . ': ' . implode(', ', (array) ($field['messages'] ?? []));
                }
                $message .= ' (' . implode('; ', $fields) . ')';
            }

            return $message;
        }

        $message = 'Hetzner API returned HTTP ' . $code;

        if ($code === 401 || $code === 403) {
            return $message . ' - the API token was rejected. Generate a Read & Write token in the '
                . 'Hetzner Console (Project > Security > API tokens) and paste it again.';
        }

        // No JSON error object means something other than the API answered
        // (proxy, firewall, captive portal). Show what actually came back.
        $snippet = trim(strip_tags($raw));

        if ($snippet !== '') {
            return $message . ' - ' . mb_substr((string) preg_replace('/\s+/', ' ', $snippet), 0, 200);
        }

        return $message . ' with an empty response body.';
    }

    /** @return array{raw:string,code:int,error:string,headers:array<string,string>} */
    private function curl(string $method, string $url, string $token, mixed $body): array
    {
        $headers = [];
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $token,
                'Content-Type: application/json',
                'Accept: application/json',
                'User-Agent: WHMCS-HetznerCloud/' . (defined('HETZNERCLOUD_VERSION') ? HETZNERCLOUD_VERSION : '3.0.0'),
            ],
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headers): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
        ]);

        if ($body !== null && in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
        }

        $raw = curl_exec($ch);
        $result = [
            'raw' => is_string($raw) ? $raw : '',
            'code' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'error' => curl_error($ch),
            'headers' => $headers,
        ];

        return $result;
    }
}
