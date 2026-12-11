<?php

namespace App\Services;

use App\Models\Tenant;

class TenantContext
{
    protected static ?Tenant $tenant = null;

    /** Depth of bypass() calls: while > 0, tenant-scoped queries are not filtered (P3-14). */
    protected static int $bypassDepth = 0;

    public static function setTenant(?Tenant $tenant): void
    {
        self::$tenant = $tenant;
    }

    /**
     * Alias for setTenant for convenience
     */
    public static function set(?Tenant $tenant): void
    {
        self::setTenant($tenant);
    }

    public static function getTenant(): ?Tenant
    {
        return self::$tenant;
    }

    public static function getTenantId(): ?int
    {
        return self::$tenant?->id;
    }

    /**
     * Alias for getTenantId for convenience
     */
    public static function getId(): ?int
    {
        return self::getTenantId();
    }

    public static function check(): bool
    {
        return ! is_null(self::$tenant);
    }

    /**
     * Clear the tenant context
     */
    public static function clear(): void
    {
        self::$tenant = null;
    }

    /**
     * Run a callback as one company, then restore the previous context (P3-14).
     * Use in commands and jobs, which have no request to set the company.
     *
     * @template T
     *
     * @param  callable(Tenant): T  $callback
     * @return T
     */
    public static function run(Tenant $tenant, callable $callback): mixed
    {
        $previous = self::$tenant;
        self::$tenant = $tenant;

        try {
            return $callback($tenant);
        } finally {
            self::$tenant = $previous;
        }
    }

    /**
     * Run a callback that deliberately reads across all companies (repair and maintenance commands).
     * Outside this, a query on a tenant-scoped model with no company returns nothing (P3-14).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function bypass(callable $callback): mixed
    {
        self::$bypassDepth++;

        try {
            return $callback();
        } finally {
            self::$bypassDepth--;
        }
    }

    public static function isBypassed(): bool
    {
        return self::$bypassDepth > 0;
    }
}
