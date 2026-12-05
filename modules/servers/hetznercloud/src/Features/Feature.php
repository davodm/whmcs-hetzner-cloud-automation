<?php

declare(strict_types=1);

namespace LastWall\HetznerCloud\Features;

use LastWall\HetznerCloud\Api\Client;
use LastWall\HetznerCloud\Resources\Owned;
use LastWall\HetznerCloud\Support\Env;
use LastWall\HetznerCloud\Support\Result;
use LastWall\HetznerCloud\Whmcs\Services;

/** Shared plumbing of the per-service feature modules. */
abstract class Feature
{
    /** @param array<string,mixed> $params WHMCS module params */
    public function __construct(protected readonly Client $client, protected readonly array $params)
    {
    }

    protected function serviceId(): int
    {
        return (int) ($this->params['serviceid'] ?? 0);
    }

    protected function serverId(): ?int
    {
        return Services::serverId($this->params);
    }

    protected function owned(): Owned
    {
        return new Owned($this->client, $this->serviceId(), $this->serverId());
    }

    protected function refused(): Result
    {
        return Result::fail(Env::t('feature_disabled'));
    }

    protected function noServer(): Result
    {
        return Result::fail(Env::t('server_missing'));
    }

    /**
     * Wrap a plain API response: success message on ok, API message on error.
     *
     * @param array{success:bool,message:string,data?:array<mixed>} $response
     */
    protected function done(array $response, ?string $message = null, mixed $data = null): Result
    {
        return $response['success']
            ? Result::ok($message ?? Env::t('success'), $data)
            : Result::fail($response['message']);
    }
}
