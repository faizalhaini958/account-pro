<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\ChartOfAccount;
use App\Models\OpeningBalance;
use App\Models\Tenant;
use App\Services\OpeningBalanceService;
use App\Services\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * P2-14: one-off posting of opening balances entered before they reached the ledger.
 *
 * For every tenant with non-zero chart_of_accounts / bank_accounts opening_balance fields
 * and no active opening entry, posts the "Opening Balances" journal entry exactly as
 * OpeningBalanceService::rebuild() does when a user saves an opening balance.
 * Tenants that already have one are skipped, so re-running is safe.
 *
 * Dry run by default. --apply writes an undo file (the entries created) and an audit log per tenant.
 */
class PostOpeningBalances extends Command
{
    protected $signature = 'accounting:post-opening-balances
        {--tenant= : Only this tenant id}
        {--apply : Post the entries (default is a dry run)}';

    protected $description = 'Post the Opening Balances journal entry for tenants whose opening balance fields are not in the ledger yet (dry run by default)';

    public function handle(OpeningBalanceService $service): int
    {
        $tenants = Tenant::query()
            ->when($this->option('tenant'), fn ($q, $id) => $q->whereKey($id))
            ->orderBy('id')
            ->get();

        $previous = TenantContext::getTenant();
        $created = [];
        $pending = 0;

        try {
            foreach ($tenants as $tenant) {
                TenantContext::setTenant($tenant);
                $result = $this->processTenant($tenant, $service);

                if ($result === true) {
                    $pending++;
                } elseif (is_array($result)) {
                    $pending++;
                    $created[] = $result;
                }
            }
        } finally {
            TenantContext::setTenant($previous);
        }

        if ($pending === 0) {
            $this->info('Nothing to post.');

            return self::SUCCESS;
        }

        if (! $this->option('apply')) {
            $this->warn("{$pending} tenant(s) would get an opening entry. Dry run only. Back up the database, then re-run with --apply.");

            return self::SUCCESS;
        }

        $path = $this->writeUndoFile($created);
        $this->info('Done. '.count($created).' opening entr'.(count($created) === 1 ? 'y' : 'ies')." posted. Undo file: {$path}");

        return self::SUCCESS;
    }

    /**
     * @return array|bool|null created row on --apply, true when it would post (dry run), null if skipped
     */
    private function processTenant(Tenant $tenant, OpeningBalanceService $service): array|bool|null
    {
        if (OpeningBalance::active()->exists()) {
            return null;
        }

        try {
            $plan = $service->plan();
        } catch (RuntimeException $e) {
            $this->warn("Tenant {$tenant->id} ({$tenant->name}): {$e->getMessage()} Skipped.");

            return null;
        }

        if ($plan['lines'] === []) {
            return null;
        }

        $accounts = ChartOfAccount::withTrashed()
            ->whereIn('id', array_column($plan['lines'], 'account_id'))
            ->get(['id', 'code', 'name'])
            ->keyBy('id');

        $this->line('');
        $this->info("Tenant {$tenant->id} ({$tenant->name}): opening entry dated {$plan['date']->toDateString()}");
        $this->table(['account', 'debit', 'credit'], array_map(fn ($line) => [
            $accounts[$line['account_id']]->code.' '.$accounts[$line['account_id']]->name,
            $line['debit'] === '0' ? '' : number_format((float) $line['debit'], 2),
            $line['credit'] === '0' ? '' : number_format((float) $line['credit'], 2),
        ], $plan['lines']));

        foreach ($plan['warnings'] as $warning) {
            $this->warn("  {$warning}");
        }

        if (! $this->option('apply')) {
            return true;
        }

        return DB::transaction(function () use ($tenant, $service) {
            $entry = $service->rebuild();
            $version = OpeningBalance::active()->latest('id')->firstOrFail();

            AuditLog::create([
                'tenant_id' => $tenant->id,
                'user_id' => null,
                'action' => 'opening_balances_posted',
                'model_type' => OpeningBalance::class,
                'model_id' => $version->id,
                'old_values' => null,
                'new_values' => [
                    'journal_entry_id' => $entry->id,
                    'number' => $entry->number,
                    'date' => $entry->date->toDateString(),
                    'lines' => $entry->lines->map(fn ($l) => [$l->account_id, $l->type, (string) $l->amount])->all(),
                    'command' => 'accounting:post-opening-balances',
                ],
            ]);

            return [
                'tenant_id' => $tenant->id,
                'opening_balance_id' => $version->id,
                'journal_entry_id' => $entry->id,
                'number' => $entry->number,
            ];
        });
    }

    private function writeUndoFile(array $rows): string
    {
        $dir = storage_path('app/repairs');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $path = $dir.'/post-opening-balances-'.now()->format('Ymd-His').'.json';
        file_put_contents($path, json_encode([
            'undo' => 'Each entry below is a normal posted entry. To undo, set the opening balances to zero '
                .'(the app then reverses the entry), or post a reversal of the listed journal entry.',
            'created' => $rows,
        ], JSON_PRETTY_PRINT));

        return $path;
    }
}
