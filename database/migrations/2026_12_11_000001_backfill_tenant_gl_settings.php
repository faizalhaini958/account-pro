<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * P1-01: give every existing tenant an explicit `settings.gl` map so postings
 * stop relying on hard-coded account codes.
 *
 * Idempotent. Only fills missing keys, except for values that are certainly
 * wrong: codes that no longer exist in the tenant's chart, and the legacy
 * Settings-page defaults (AR 1200 / SST 2102) on the TenantObserver chart,
 * where 1200 is Fixed Assets and 2102 is Credit Card Payable.
 */
return new class extends Migration
{
    /** Same as TenantObserver::DEFAULT_GL_SETTINGS at the time of writing (frozen here on purpose). */
    private const OBSERVER_CHART_MAP = [
        'ar_account' => '1110',
        'ap_account' => '2101',
        'sales_account' => '4100',
        'tax_payable' => '2110',
        'inventory' => '1120',
        'cogs_account' => '5100',
    ];

    public function up(): void
    {
        DB::table('tenants')->orderBy('id')->each(function ($tenant) {
            $this->backfillTenant($tenant);
        });
    }

    public function down(): void
    {
        // Data backfill only adds/corrects mapping keys; nothing to undo.
    }

    private function backfillTenant(object $tenant): void
    {
        $settings = json_decode($tenant->settings ?? '', true);
        $settings = is_array($settings) ? $settings : [];
        $gl = is_array($settings['gl'] ?? null) ? $settings['gl'] : [];
        $original = $gl;

        /** @var Collection<string, object> $accounts */
        $accounts = DB::table('chart_of_accounts')
            ->where('tenant_id', $tenant->id)
            ->whereNull('deleted_at')
            ->get(['id', 'code', 'name', 'type', 'subtype'])
            ->keyBy('code');

        $isObserverChart = ($accounts['1110']->subtype ?? null) === 'receivable';

        // The UI used to save SST under `tax_account`; posting reads `tax_payable`.
        if (array_key_exists('tax_account', $gl)) {
            if (empty($gl['tax_payable']) && ! empty($gl['tax_account'])) {
                $gl['tax_payable'] = $gl['tax_account'];
            }
            unset($gl['tax_account']);
        }

        $legacyWrongOnObserverChart = ['ar_account' => '1200', 'tax_payable' => '2102'];

        foreach ($gl as $role => $code) {
            if ($code === null || $code === '') {
                unset($gl[$role]);

                continue;
            }

            if (! isset($accounts[(string) $code])) {
                Log::warning("GL backfill: tenant {$tenant->id} gl.{$role}={$code} does not exist; removed.");
                unset($gl[$role]);

                continue;
            }

            if ($isObserverChart && ($legacyWrongOnObserverChart[$role] ?? null) === (string) $code) {
                Log::warning("GL backfill: tenant {$tenant->id} gl.{$role}={$code} points at {$accounts[$code]->name}; replaced.");
                unset($gl[$role]);
            }
        }

        $defaults = $isObserverChart
            ? array_filter(self::OBSERVER_CHART_MAP, fn ($code) => isset($accounts[$code]))
            : $this->detectByName($accounts);

        foreach ($defaults as $role => $code) {
            if (empty($gl[$role])) {
                $gl[$role] = $code;
            }
        }

        $unresolved = array_diff(['ar_account', 'sales_account', 'tax_payable'], array_keys($gl));
        if ($unresolved) {
            Log::warning("GL backfill: tenant {$tenant->id} has no account for: ".implode(', ', $unresolved)
                .'. The owner must map them in Company Settings → GL Accounts.');
        }

        if ($gl === $original && array_key_exists('gl', $settings)) {
            return;
        }

        $settings['gl'] = $gl;

        DB::table('tenants')->where('id', $tenant->id)->update([
            'settings' => json_encode($settings),
        ]);
    }

    /**
     * Legacy ChartOfAccountSeeder chart (1200 = Accounts Receivable, 2102 = SST Payable)
     * or a customised chart: match accounts by name.
     *
     * @param  Collection<string, object>  $accounts
     * @return array<string, string>
     */
    private function detectByName(Collection $accounts): array
    {
        $find = function (array $types, array $needles) use ($accounts): ?string {
            foreach ($needles as $needle) {
                $match = $accounts
                    ->filter(fn ($a) => in_array($a->type, $types, true) && stripos($a->name, $needle) !== false)
                    ->sortKeys()
                    ->first();
                if ($match) {
                    return (string) $match->code;
                }
            }

            return null;
        };

        return array_filter([
            'ar_account' => $find(['asset'], ['Accounts Receivable', 'Receivable', 'Penghutang']),
            'ap_account' => $find(['liability'], ['Accounts Payable', 'Pemiutang']),
            'sales_account' => $find(['income'], ['Sales Revenue', 'Sales - Goods', 'Sales', 'Jualan']),
            'tax_payable' => $find(['liability'], ['SST Payable', 'Sales Tax Payable', 'SST']),
            'inventory' => $find(['asset'], ['Inventory', 'Inventori', 'Stock']),
            'cogs_account' => $find(['cogs', 'expense'], ['Cost of Goods Sold', 'Kos Jualan']),
        ]);
    }
};
