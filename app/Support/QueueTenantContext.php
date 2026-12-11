<?php

namespace App\Support;

use App\Models\Tenant;
use App\Services\TenantContext;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

/**
 * P3-14: a queued job (mail, notification, job) runs as the company it was dispatched from.
 *
 * The company id travels in the job payload; the worker sets TenantContext before the job and
 * restores the previous context afterwards (the sync queue runs jobs inside the request, so
 * clearing would break the rest of the request).
 */
class QueueTenantContext
{
    public const PAYLOAD_KEY = 'tenant_id';

    /** Context to restore, per running job (a failing job fires two "after" events). */
    private static array $saved = [];

    public static function register(): void
    {
        Queue::createPayloadUsing(function () {
            $tenantId = TenantContext::getTenantId();

            return $tenantId ? [self::PAYLOAD_KEY => $tenantId] : [];
        });

        Event::listen(JobProcessing::class, function (JobProcessing $event) {
            self::$saved[spl_object_id($event->job)] = TenantContext::getTenant();

            $tenantId = $event->job->payload()[self::PAYLOAD_KEY] ?? null;
            TenantContext::setTenant($tenantId ? Tenant::find($tenantId) : null);
        });

        $restore = function ($event) {
            $key = spl_object_id($event->job);

            if (array_key_exists($key, self::$saved)) {
                TenantContext::setTenant(self::$saved[$key]);
                unset(self::$saved[$key]);
            }
        };

        Event::listen(JobProcessed::class, $restore);
        Event::listen(JobFailed::class, $restore);
        Event::listen(JobExceptionOccurred::class, $restore);
    }
}
