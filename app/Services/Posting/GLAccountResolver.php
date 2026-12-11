<?php

namespace App\Services\Posting;

use App\Exceptions\MissingGlAccountException;
use App\Models\ChartOfAccount;
use App\Services\TenantContext;
use RuntimeException;

/**
 * Resolves the GL account used for a posting role (AR, AP, sales, SST, ...).
 *
 * Order: the tenant's explicit `settings.gl.<role>` code, then the first active
 * account with the role's subtype. There are no hard-coded code fallbacks: if
 * nothing matches, posting fails with MissingGlAccountException.
 */
class GLAccountResolver
{
    /** Role key => subtype used when the tenant has no explicit setting. */
    public const SUBTYPE_FALLBACK = [
        'ar_account' => 'receivable',
        'ap_account' => 'payable',
        'sales_account' => 'sales',
        'tax_payable' => 'tax_payable',
        'inventory' => 'inventory',
        'cogs_account' => 'cogs',
    ];

    /** Roles that can be configured in Company Settings → GL Accounts. */
    public const CONFIGURABLE_ROLES = [
        'ar_account', 'ap_account', 'sales_account', 'tax_payable', 'inventory', 'cogs_account', 'sales_returns_account',
    ];

    /**
     * @throws MissingGlAccountException
     */
    public function getAccountId(string $role): int
    {
        $tenant = TenantContext::getTenant()
            ?? throw new RuntimeException('GL resolution requires a tenant context.');

        $code = data_get($tenant->settings, "gl.{$role}");

        $query = ChartOfAccount::query()
            ->where('tenant_id', $tenant->id)
            ->where('is_active', true);

        if ($code) {
            $account = $query->where('code', $code)->first();
        } elseif (isset(self::SUBTYPE_FALLBACK[$role])) {
            $account = $query->where('subtype', self::SUBTYPE_FALLBACK[$role])->orderBy('code')->first();
        } else {
            $account = null;
        }

        return $account?->id ?? throw new MissingGlAccountException($role, $tenant->id);
    }

    /**
     * Validation rules for a submitted `gl_settings` array: every code must be an
     * account of this tenant.
     */
    public static function validationRules(int $tenantId): array
    {
        $rules = ['gl_settings' => ['nullable', 'array']];

        foreach (self::CONFIGURABLE_ROLES as $role) {
            $rules["gl_settings.{$role}"] = [
                'nullable',
                'string',
                \Illuminate\Validation\Rule::exists('chart_of_accounts', 'code')
                    ->where('tenant_id', $tenantId)
                    ->whereNull('deleted_at'),
            ];
        }

        return $rules;
    }

    /**
     * Merge submitted GL settings into the tenant's existing `settings`, keeping
     * roles the form did not send. An empty value clears the role (subtype fallback).
     */
    public static function mergeSettings(array $settings, ?array $submitted): array
    {
        if ($submitted === null) {
            return $settings;
        }

        $gl = is_array($settings['gl'] ?? null) ? $settings['gl'] : [];
        unset($gl['tax_account']); // legacy key, replaced by tax_payable

        foreach (self::CONFIGURABLE_ROLES as $role) {
            if (! array_key_exists($role, $submitted)) {
                continue;
            }
            if ($submitted[$role] === null || $submitted[$role] === '') {
                unset($gl[$role]);
            } else {
                $gl[$role] = (string) $submitted[$role];
            }
        }

        $settings['gl'] = $gl;

        return $settings;
    }

    /**
     * Get the current tenant's account by code (e.g. 1101 Cash in Hand).
     */
    public function getAccount(string $code): ?ChartOfAccount
    {
        return ChartOfAccount::where('code', $code)->first();
    }
}
