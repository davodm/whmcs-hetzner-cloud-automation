<?php

declare(strict_types=1);

namespace LastWall\HetznerCloud\Queue;

use LastWall\HetznerCloud\Support\Env;

/**
 * Runs due jobs. A handler returns null on success or an error string to retry.
 */
final class Worker
{
    /** @var array<string,callable(array<string,mixed>):?string> */
    private array $handlers;

    /** @param array<string,callable(array<string,mixed>):?string> $handlers type => handler(params) */
    public function __construct(array $handlers)
    {
        $this->handlers = $handlers;
    }

    /**
     * @return array{done:int,retried:int,failed:int}
     */
    public function run(int $limit = 10): array
    {
        $stats = ['done' => 0, 'retried' => 0, 'failed' => 0];

        foreach (Queue::claim($limit) as $job) {
            $handler = $this->handlers[$job->type] ?? null;
            $payload = (array) json_decode((string) $job->payload, true);

            try {
                $error = $handler ? $handler($payload) : "unknown job type {$job->type}";
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }

            if ($error === null) {
                Queue::complete((int) $job->id);
                $stats['done']++;
                continue;
            }

            if (Queue::fail((int) $job->id, $error)) {
                $stats['failed']++;
                self::alert($job, $error);
            } else {
                $stats['retried']++;
            }
        }

        return $stats;
    }

    /** Terminal failure: surface it in the WHMCS activity log and module log. */
    private static function alert(\stdClass $job, string $error): void
    {
        $message = "Hetzner Cloud: job #{$job->id} ({$job->type}) for service #{$job->service_id} failed permanently: {$error}";

        Env::log('Queue/Failed', ['job' => $job->id, 'type' => $job->type, 'service' => $job->service_id], $error);

        if (function_exists('logActivity')) {
            logActivity($message);
        }
    }
}
