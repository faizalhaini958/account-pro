<?php

namespace App\Traits;

use App\Services\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Company isolation for models with a tenant_id.
 *
 * P3-14: fail closed. With no company in context (console, queue, or a request before CheckTenant)
 * a query returns nothing instead of every company's rows. Code that must read across companies
 * says so with TenantContext::bypass(); code working for one company uses TenantContext::run().
 * Creating a row without a company throws instead of saving tenant_id = null.
 */
trait TenantScoped
{
    protected static function bootTenantScoped(): void
    {
        static::addGlobalScope('tenant', function (Builder $builder) {
            if (TenantContext::check()) {
                $builder->where(static::getQualifiedTenantColumn(), TenantContext::getTenantId());
            } elseif (TenantContext::isBypassed()) {
                // Deliberate cross-company read (maintenance commands).
            } elseif (auth()->check() && auth()->user()->current_tenant_id) {
                // Signed in but CheckTenant has not run yet; CheckTenant nulls ids without membership.
                $builder->where(static::getQualifiedTenantColumn(), auth()->user()->current_tenant_id);
            } else {
                $builder->whereRaw('1 = 0');
            }
        });

        static::creating(function (Model $model) {
            if (!$model->tenant_id) {
                if (TenantContext::check()) {
                    $model->tenant_id = TenantContext::getTenantId();
                } elseif (auth()->check() && auth()->user()->current_tenant_id) {
                    $model->tenant_id = auth()->user()->current_tenant_id;
                }
            }

            if (!$model->tenant_id) {
                throw new LogicException(sprintf('Cannot create %s without a company: set TenantContext or tenant_id.', $model::class));
            }
        });
    }

    /**
     * The company the record belongs to. Models that define their own tenant() keep theirs.
     * (DeliveryOrder had none, so its PDF failed; found by the P4-07 route smoke test.)
     */
    public function tenant(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Tenant::class);
    }

    protected static function getQualifiedTenantColumn(): string
    {
        return (new static())->getTable() . '.tenant_id';
    }
}
