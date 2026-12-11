<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P3-07: the scheduler writes a heartbeat every minute; the admin dashboard warns when it is stale
 * (no cron job on the server means no emails and no scheduled jobs).
 */
class SchedulerHealth
{
    public const CACHE_KEY = 'scheduler:last_run';

    public const STALE_AFTER_MINUTES = 5;

    public static function beat(): void
    {
        Cache::forever(self::CACHE_KEY, now()->toIso8601String());
    }

    public static function lastRun(): ?Carbon
    {
        $value = Cache::get(self::CACHE_KEY);

        return $value ? Carbon::parse($value) : null;
    }

    /**
     * @return array{last_run: ?string, stale: bool, failed_jobs: int, pending_jobs: int}
     */
    public static function summary(): array
    {
        $lastRun = self::lastRun();

        return [
            'last_run' => $lastRun?->toIso8601String(),
            'stale' => ! $lastRun || $lastRun->lt(now()->subMinutes(self::STALE_AFTER_MINUTES)),
            'failed_jobs' => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0,
            'pending_jobs' => Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0,
        ];
    }
}
