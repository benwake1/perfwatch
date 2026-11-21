<?php

namespace App\Support;

use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * When each background job last finished without error, so the status page
 * can tell "ran an hour ago" from "hasn't run since Tuesday". The scheduler
 * records these through onSuccess(); the lab worker writes its own.
 */
class Heartbeat
{
    public const PREFIX = 'perf:heartbeat:';

    public static function beat(string $job, ?int $now = null): void
    {
        try {
            Redis::set(self::PREFIX.$job, $now ?? time());
        } catch (Throwable) {
            // Redis being down shows up on the status page on its own.
        }
    }

    /** @return array<string, ?int> unix time of each job's last success, null when never recorded */
    public static function get(array $jobs): array
    {
        if (! $jobs) {
            return [];
        }
        $values = Redis::mget(array_map(fn ($j) => self::PREFIX.$j, $jobs));

        return array_combine($jobs, array_map(fn ($v) => $v === null || $v === false ? null : (int) $v, $values));
    }
}
