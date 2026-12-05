<?php

declare(strict_types=1);

namespace LastWall\HetznerCloud\Queue;

use WHMCS\Database\Capsule;

/**
 * Persistent job queue in mod_hetznercloud_jobs.
 *
 * One open job per (service_id, type): enqueueing again returns the existing
 * job, so a retried WHMCS hook never doubles the work. A job is claimed by
 * moving locked_until forward, which keeps overlapping cron runs apart.
 */
final class Queue
{
    public const TABLE = 'mod_hetznercloud_jobs';
    public const LOCK_SECONDS = 300;

    public static function install(): void
    {
        $schema = Capsule::schema();

        if ($schema->hasTable(self::TABLE)) {
            return;
        }

        $schema->create(self::TABLE, function ($table) {
            $table->increments('id');
            $table->integer('service_id')->index();
            $table->string('type', 32);
            $table->text('payload')->nullable();
            $table->string('status', 16)->default('pending')->index();
            $table->integer('attempts')->default(0);
            $table->integer('max_attempts')->default(6);
            $table->integer('run_at')->default(0);
            $table->integer('locked_until')->default(0);
            $table->text('last_error')->nullable();
            $table->integer('created_at')->default(0);
        });
    }

    /**
     * @param array<string,mixed> $payload
     * @return int job id (the existing one when a job of this kind is still open)
     */
    public static function enqueue(int $serviceId, string $type, array $payload = [], int $delay = 0, int $maxAttempts = 6): int
    {
        self::install();

        $open = Capsule::table(self::TABLE)
            ->where('service_id', $serviceId)->where('type', $type)->where('status', 'pending')
            ->value('id');

        if ($open) {
            return (int) $open;
        }

        return (int) Capsule::table(self::TABLE)->insertGetId([
            'service_id' => $serviceId,
            'type' => $type,
            'payload' => json_encode($payload),
            'status' => 'pending',
            'attempts' => 0,
            'max_attempts' => $maxAttempts,
            'run_at' => time() + $delay,
            'locked_until' => 0,
            'created_at' => time(),
        ]);
    }

    /**
     * Claim up to $limit due jobs. A job another worker holds is skipped.
     *
     * @return list<\stdClass>
     */
    public static function claim(int $limit = 10): array
    {
        $now = time();
        $claimed = [];

        $due = Capsule::table(self::TABLE)
            ->where('status', 'pending')->where('run_at', '<=', $now)->where('locked_until', '<', $now)
            ->orderBy('run_at')->limit($limit)->pluck('id');

        foreach ($due as $id) {
            // The conditional update is the lock: only one worker sees 1 affected row.
            $won = Capsule::table(self::TABLE)
                ->where('id', $id)->where('status', 'pending')->where('locked_until', '<', $now)
                ->update(['locked_until' => $now + self::LOCK_SECONDS]);

            if ($won) {
                $job = Capsule::table(self::TABLE)->where('id', $id)->first();
                if ($job !== null) {
                    $claimed[] = $job;
                }
            }
        }

        return $claimed;
    }

    public static function complete(int $id): void
    {
        Capsule::table(self::TABLE)->where('id', $id)
            ->update(['status' => 'done', 'locked_until' => 0, 'last_error' => null]);
    }

    /**
     * Record a failed attempt: back off, or give up after max_attempts.
     *
     * @return bool true when the job is now permanently failed
     */
    public static function fail(int $id, string $error): bool
    {
        $job = Capsule::table(self::TABLE)->where('id', $id)->first();

        if (!$job) {
            return false;
        }

        $attempts = (int) $job->attempts + 1;
        $dead = $attempts >= (int) $job->max_attempts;

        Capsule::table(self::TABLE)->where('id', $id)->update([
            'attempts' => $attempts,
            'status' => $dead ? 'failed' : 'pending',
            'run_at' => time() + self::backoff($attempts),
            'locked_until' => 0,
            'last_error' => substr($error, 0, 2000),
        ]);

        return $dead;
    }

    /** Admin "retry": give a failed job a fresh set of attempts. */
    public static function retry(int $id): void
    {
        Capsule::table(self::TABLE)->where('id', $id)->where('status', 'failed')->update([
            'status' => 'pending', 'attempts' => 0, 'run_at' => time(), 'locked_until' => 0,
        ]);
    }

    /** 1m, 2m, 4m ... capped at one hour. */
    public static function backoff(int $attempts): int
    {
        return min(3600, 30 * (2 ** max(1, $attempts)));
    }

    /** @return list<\stdClass> */
    public static function recent(int $limit = 50): array
    {
        return array_values(Capsule::table(self::TABLE)->whereIn('status', ['pending', 'failed'])
            ->orderByDesc('id')->limit($limit)->get()->all());
    }

    /** Drop finished jobs older than $days; failed ones stay for the admin. */
    public static function purge(int $days = 30): int
    {
        return Capsule::table(self::TABLE)->where('status', 'done')
            ->where('created_at', '<', time() - $days * 86400)->delete();
    }
}
