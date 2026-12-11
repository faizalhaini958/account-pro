<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\JournalEntry;
use App\Models\OpeningBalance;
use App\Models\Tenant;
use App\Services\Posting\Rules\OpeningBalancePostingRule;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * P2-14: opening balances live in the general ledger as ONE posted journal entry per
 * tenant ("Opening Balances"), balanced against 3900 Opening Balance Equity.
 *
 * Inputs are the `opening_balance` fields:
 * - chart_of_accounts.opening_balance on the side given by opening_balance_type;
 * - bank_accounts.opening_balance, debit to the linked GL account (negative = overdraft, credit).
 *
 * Double counting: when a GL account is linked to bank accounts that carry an opening
 * balance, those bank openings (summed) are the account's opening and its own CoA field
 * is ignored. The forms refuse to set both, so this only matters for legacy data.
 *
 * Date: the day before the tenant's start, where the start is financial_year_start, moved
 * back to the earliest journal entry if one is older (an opening must precede every
 * transaction), or today when neither exists.
 *
 * Changes are reversals, never edits: rebuild() reverses the active entry with an entry
 * dated the same day and posts a new version, so reports at any date see exactly one opening.
 */
class OpeningBalanceService
{
    public const EQUITY_CODE = '3900';

    public function __construct(private readonly PostingService $posting) {}

    /**
     * Re-post the tenant's opening balances from the current fields. Call it inside the
     * transaction that changes a field. Returns the active entry, or null when all are zero.
     */
    public function rebuild(): ?JournalEntry
    {
        return DB::transaction(function () {
            $tenantId = $this->tenantId();

            // One rebuild per tenant at a time.
            DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->first();

            $plan = $this->plan();
            $current = OpeningBalance::active()->latest('id')->lockForUpdate()->first();
            $currentEntry = $current?->journalEntry()->with('lines')->first();

            if ($current && $currentEntry && $this->matches($current, $currentEntry, $plan)) {
                return $currentEntry;
            }

            if ($current) {
                $reversal = $currentEntry
                    ? $this->posting->post($current, OpeningBalancePostingRule::reversalOf($currentEntry))
                    : null;
                $current->update(['reversal_entry_id' => $reversal?->id, 'reversed_at' => now()]);
            }

            if ($plan['lines'] === []) {
                return null;
            }

            $version = OpeningBalance::create([
                'tenant_id' => $tenantId,
                'date' => $plan['date']->toDateString(),
                'total' => $plan['total'],
            ]);
            $entry = $this->posting->post($version, new OpeningBalancePostingRule($plan['lines']));
            $version->update(['journal_entry_id' => $entry->id]);

            return $entry;
        });
    }

    /**
     * Run a change to an opening balance field and, when it returns true, rebuild the
     * opening entry in the same transaction. Failures become a validation error.
     *
     * @param  callable(): bool  $change
     *
     * @throws ValidationException
     */
    public function rebuildAfter(callable $change, string $field = 'opening_balance'): void
    {
        try {
            DB::transaction(function () use ($change) {
                if ($change()) {
                    $this->rebuild();
                }
            });
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages([$field => $e->getMessage()]);
        }
    }

    /**
     * What rebuild() would post, without writing anything.
     *
     * @return array{date: Carbon, total: string, lines: list<array{account_id: int, debit: string, credit: string, description: string}>, warnings: list<string>}
     */
    public function plan(): array
    {
        $warnings = [];
        $signed = []; // account id => cents, debit positive

        $bankCents = [];
        foreach (BankAccount::where('opening_balance', '!=', 0)->get(['id', 'account_id', 'opening_balance']) as $bank) {
            $bankCents[$bank->account_id] = ($bankCents[$bank->account_id] ?? 0) + self::cents($bank->opening_balance);
        }

        $coaWithOpening = ChartOfAccount::where('opening_balance', '!=', 0)->orderBy('code')->get();
        foreach ($coaWithOpening as $account) {
            if ($account->code === self::EQUITY_CODE) {
                $warnings[] = "{$account->code} {$account->name}: its own opening balance is ignored (it is the balancing account).";

                continue;
            }
            if (array_key_exists($account->id, $bankCents)) {
                $warnings[] = "{$account->code} {$account->name}: CoA opening balance ignored; the linked bank account(s) carry the opening.";

                continue;
            }
            $cents = self::cents($account->opening_balance);
            $signed[$account->id] = $account->opening_balance_type === 'credit' ? -$cents : $cents;

            if ($account->opening_balance_type !== $this->naturalSide($account->type)) {
                $warnings[] = "{$account->code} {$account->name}: opening balance on the {$account->opening_balance_type} side (not its natural side); check it.";
            }
        }

        foreach ($bankCents as $accountId => $cents) {
            $signed[$accountId] = ($signed[$accountId] ?? 0) + $cents;
        }

        $signed = array_filter($signed, fn (int $cents) => $cents !== 0);
        $lines = [];
        $debitTotal = 0;

        if ($signed !== []) {
            $codes = ChartOfAccount::withTrashed()->whereIn('id', array_keys($signed))->pluck('code', 'id');
            uksort($signed, fn ($a, $b) => strcmp((string) $codes[$a], (string) $codes[$b]));

            foreach ($signed as $accountId => $cents) {
                $lines[] = $this->line($accountId, $cents, 'Opening balance');
            }

            $net = array_sum($signed);
            if ($net !== 0) {
                $equity = ChartOfAccount::where('code', self::EQUITY_CODE)->first()
                    ?? throw new RuntimeException('Akaun 3900 Opening Balance Equity tiada. (Account 3900 Opening Balance Equity is missing; add it to the chart of accounts first.)');
                $lines[] = $this->line($equity->id, -$net, 'Opening balance equity');
            }

            $debitTotal = array_sum(array_map(fn ($line) => self::cents($line['debit']), $lines));
        }

        return [
            'date' => $this->openingDate(),
            'total' => $this->amount($debitTotal),
            'lines' => $lines,
            'warnings' => $warnings,
        ];
    }

    /** The day before the tenant's start (see class doc). */
    public function openingDate(): Carbon
    {
        $tenant = Tenant::find($this->tenantId());

        $earliest = JournalEntry::query()
            ->where(fn ($q) => $q->whereNull('reference_type')->orWhere('reference_type', '!=', OpeningBalance::class))
            ->min('date');

        $start = $tenant?->financial_year_start ? Carbon::parse($tenant->financial_year_start) : null;
        if ($earliest && (! $start || Carbon::parse($earliest)->lt($start))) {
            $start = Carbon::parse($earliest);
        }

        return ($start ?? Carbon::today())->copy()->startOfDay()->subDay();
    }

    public function naturalSide(string $type): string
    {
        return in_array($type, ['asset', 'expense', 'cogs'], true) ? 'debit' : 'credit';
    }

    private function matches(OpeningBalance $current, JournalEntry $entry, array $plan): bool
    {
        if ($current->date->toDateString() !== $plan['date']->toDateString()) {
            return false;
        }

        $existing = $entry->lines
            ->map(fn ($line) => $line->account_id.':'.($line->type === 'debit' ? 1 : -1) * self::cents($line->amount))
            ->sort()->values()->all();
        $planned = collect($plan['lines'])
            ->map(fn ($line) => $line['account_id'].':'.(self::cents($line['debit']) - self::cents($line['credit'])))
            ->sort()->values()->all();

        return $existing === $planned;
    }

    /** @return array{account_id: int, debit: string, credit: string, description: string} */
    private function line(int $accountId, int $signedCents, string $description): array
    {
        return [
            'account_id' => $accountId,
            'debit' => $signedCents > 0 ? $this->amount($signedCents) : '0',
            'credit' => $signedCents < 0 ? $this->amount(-$signedCents) : '0',
            'description' => $description,
        ];
    }

    /** Integer cents of a money value (decimal string, numeric input or float). */
    public static function cents(mixed $value): int
    {
        return (int) round(((float) ($value ?? 0)) * 100);
    }

    public static function isZero(mixed $value): bool
    {
        return self::cents($value) === 0;
    }

    private function amount(int $cents): string
    {
        return bcdiv((string) $cents, '100', 2);
    }

    private function tenantId(): int
    {
        return TenantContext::getTenantId()
            ?? throw new RuntimeException('Opening balances require a tenant context.');
    }
}
