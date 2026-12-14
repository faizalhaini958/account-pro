<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Sales\CustomerStatementBuilder;
use App\Services\Sales\StatementSender;
use App\Services\TenantContext;
use Illuminate\Console\Command;

/**
 * G3-02: on the 1st of each month, email last month's Statement of Account to every customer with a
 * balance and an email, for companies that turned it on (Sales → Statements; off by default).
 * Runs at most once per month and company (batch `auto-statements-YYYY-MM`).
 */
class SendMonthlyStatements extends Command
{
    protected $signature = 'statements:send-monthly
        {--month= : Month to send (YYYY-MM), default last month}
        {--tenant= : Only this company id}
        {--dry-run : List, send nothing}';

    protected $description = 'Email last month\'s statements of account (companies that opted in)';

    public function handle(StatementSender $sender): int
    {
        $month = $this->option('month') ?: now()->subMonthNoOverflow()->format('Y-m');
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            $this->error('--month must be YYYY-MM.');

            return self::FAILURE;
        }
        $batch = "auto-statements-{$month}";

        $tenants = Tenant::query()
            ->where('is_active', true)
            ->when($this->option('tenant'), fn ($q, $id) => $q->whereKey($id))
            ->orderBy('id')
            ->get()
            ->filter(fn (Tenant $tenant) => (bool) data_get($tenant->settings, StatementSender::MONTHLY_SETTING, false));

        foreach ($tenants as $tenant) {
            TenantContext::run($tenant, function () use ($tenant, $sender, $month, $batch) {
                if (StatementSender::batchExists($batch)) {
                    $this->line("{$tenant->name} (#{$tenant->id}): already sent for {$month}");

                    return;
                }

                if ($this->option('dry-run')) {
                    [, $to] = StatementSender::monthPeriod($month);
                    $withEmail = collect($sender->monthlyCandidates($to))->whereNotNull('email')->count();
                    $this->line("{$tenant->name} (#{$tenant->id}): would send {$withEmail}");

                    return;
                }

                $locale = data_get($tenant->settings, StatementSender::LOCALE_SETTING, 'ms');
                $locale = in_array($locale, CustomerStatementBuilder::LOCALES, true) ? $locale : 'ms';

                $result = $sender->sendMonth($month, $locale, true, null, $batch);
                $this->line("{$tenant->name} (#{$tenant->id}): {$result['sent']} sent, {$result['skipped']} without email");
            });
        }

        return self::SUCCESS;
    }
}
