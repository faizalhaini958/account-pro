<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\BankReconciliation;
use App\Models\JournalLine;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BankReconciliationService
{
    /**
     * Get unreconciled transactions for a bank account
     */
    public function getUnreconciledTransactions(BankAccount $bankAccount, ?Carbon $upToDate = null): array
    {
        $upToDate = $upToDate ?? now();

        // Get all journal lines for this bank account
        $transactions = JournalLine::where('account_id', $bankAccount->account_id)
            ->whereHas('journalEntry', function ($q) use ($upToDate) {
                $q->where('status', 'posted')
                    ->where('date', '<=', $upToDate);
            })
            ->with('journalEntry')
            ->orderBy('created_at')
            ->get();

        $unreconciled = [];
        $balance = 0;

        foreach ($transactions as $line) {
            $debit = $line->type === 'debit' ? $line->amount : 0;
            $credit = $line->type === 'credit' ? $line->amount : 0;
            $amount = $debit - $credit;
            $balance += $amount;

            $unreconciled[] = [
                'id' => $line->id,
                'date' => $line->journalEntry->date->format('Y-m-d'),
                'reference' => $line->journalEntry->reference,
                'description' => $line->description,
                'debit' => $debit,
                'credit' => $credit,
                'amount' => $amount,
                'balance' => $balance,
                'reconciled' => $line->bank_reconciliation_id !== null,
            ];
        }

        return [
            'transactions' => $unreconciled,
            'book_balance' => $balance,
        ];
    }

    /**
     * Calculate bank reconciliation
     */
    public function reconcile(
        BankAccount $bankAccount,
        float $statementBalance,
        Carbon $statementDate,
        array $reconciledTransactionIds
    ): array {
        $allTransactions = $this->getUnreconciledTransactions($bankAccount, $statementDate);

        $reconciledAmount = 0;
        $unreconciledAmount = 0;

        foreach ($allTransactions['transactions'] as $transaction) {
            if (in_array($transaction['id'], $reconciledTransactionIds)) {
                $reconciledAmount += $transaction['amount'];
            } else {
                $unreconciledAmount += $transaction['amount'];
            }
        }

        $bookBalance = $allTransactions['book_balance'];
        $difference = $statementBalance - $bookBalance;

        return [
            'statement_date' => $statementDate->format('Y-m-d'),
            'statement_balance' => $statementBalance,
            'book_balance' => $bookBalance,
            'reconciled_amount' => $reconciledAmount,
            'unreconciled_amount' => $unreconciledAmount,
            'difference' => $difference,
            'balanced' => abs($difference) < 0.01,
        ];
    }

    /**
     * Get bank account balance
     */
    public function getBalance(BankAccount $bankAccount, ?Carbon $asOfDate = null): float
    {
        $asOfDate = $asOfDate ?? now();

        $balance = JournalLine::where('account_id', $bankAccount->account_id)
            ->whereHas('journalEntry', function ($q) use ($asOfDate) {
                $q->where('status', 'posted')
                    ->where('date', '<=', $asOfDate);
            })
            ->sum(\DB::raw("CASE WHEN type = 'debit' THEN amount ELSE -amount END"));

        return $balance;
    }

    /**
     * Get bank statement summary
     */
    public function getStatementSummary(
        BankAccount $bankAccount,
        Carbon $startDate,
        Carbon $endDate
    ): array {
        $openingBalance = $this->getBalance($bankAccount, $startDate->copy()->subDay());

        $transactions = JournalLine::where('account_id', $bankAccount->account_id)
            ->whereHas('journalEntry', function ($q) use ($startDate, $endDate) {
                $q->where('status', 'posted')
                    ->whereBetween('date', [$startDate, $endDate]);
            })
            ->with('journalEntry')
            ->get()
            // Statement order: by entry date, then the order the entries were made.
            ->sortBy(fn ($line) => [$line->journalEntry->date->format('Y-m-d'), $line->journal_entry_id, $line->id])
            ->values();

        $totalDeposits = $transactions->where('type', 'debit')->sum('amount');
        $totalWithdrawals = $transactions->where('type', 'credit')->sum('amount');
        $closingBalance = $openingBalance + $totalDeposits - $totalWithdrawals;

        // P4-01: the lines with a running balance, for the Statement page.
        $running = (float) $openingBalance;
        $lines = $transactions->map(function ($line) use (&$running) {
            $deposit = $line->type === 'debit' ? (float) $line->amount : 0.0;
            $withdrawal = $line->type === 'credit' ? (float) $line->amount : 0.0;
            $running = round($running + $deposit - $withdrawal, 2);

            return [
                'id' => $line->id,
                'date' => $line->journalEntry->date->format('Y-m-d'),
                'number' => $line->journalEntry->number,
                'reference' => $line->journalEntry->reference_number,
                'description' => $line->description ?: $line->journalEntry->description,
                'deposit' => $deposit,
                'withdrawal' => $withdrawal,
                'balance' => $running,
            ];
        })->all();

        return [
            'period' => [
                'start' => $startDate->format('Y-m-d'),
                'end' => $endDate->format('Y-m-d'),
            ],
            'opening_balance' => $openingBalance,
            'total_deposits' => $totalDeposits,
            'total_withdrawals' => $totalWithdrawals,
            'closing_balance' => $closingBalance,
            'transaction_count' => $transactions->count(),
            'lines' => $lines,
        ];
    }

    /**
     * The reconciliation worksheet: the open (draft) reconciliation if any, the lines
     * still to clear up to the statement date plus those ticked in the draft, what
     * earlier completed reconciliations already cleared, and the history.
     */
    public function worksheet(BankAccount $bankAccount, ?Carbon $statementDate = null): array
    {
        $draft = $this->draft($bankAccount);
        $statementDate = $statementDate ?? $draft?->statement_date ?? now();
        $date = $statementDate->toDateString();

        $lines = $this->bankLines($bankAccount)
            ->where(function ($q) use ($date, $draft) {
                $q->where(fn ($open) => $open->whereNull('bank_reconciliation_id')
                    ->whereHas('journalEntry', fn ($e) => $e->whereDate('date', '<=', $date)));
                if ($draft) {
                    $q->orWhere('bank_reconciliation_id', $draft->id);
                }
            })
            ->with('journalEntry')
            ->get()
            ->sortBy(fn ($line) => [$line->journalEntry->date->format('Y-m-d'), $line->journal_entry_id, $line->id])
            ->values();

        $last = $this->lastCompleted($bankAccount);

        return [
            'draft' => $draft ? [
                'id' => $draft->id,
                'statement_date' => $draft->statement_date->format('Y-m-d'),
                'statement_balance' => (float) $draft->statement_balance,
            ] : null,
            'statement_date' => $statementDate->format('Y-m-d'),
            'previously_cleared' => $this->previouslyCleared($bankAccount),
            'book_balance' => round((float) $this->getBalance($bankAccount, $statementDate), 2),
            'last_reconciled_date' => $last?->statement_date->format('Y-m-d'),
            'transactions' => $lines->map(function (JournalLine $line) use ($draft) {
                $debit = $line->type === 'debit' ? (float) $line->amount : 0.0;
                $credit = $line->type === 'credit' ? (float) $line->amount : 0.0;

                return [
                    'id' => $line->id,
                    'date' => $line->journalEntry->date->format('Y-m-d'),
                    'number' => $line->journalEntry->number,
                    'reference' => $line->journalEntry->reference_number,
                    'description' => $line->description ?: $line->journalEntry->description,
                    'debit' => $debit,
                    'credit' => $credit,
                    'amount' => round($debit - $credit, 2),
                    'reconciled' => $draft !== null && (int) $line->bank_reconciliation_id === $draft->id,
                ];
            })->all(),
            'history' => BankReconciliation::with('completer:id,name')
                ->where('bank_account_id', $bankAccount->id)
                ->where('status', 'completed')
                ->orderByDesc('statement_date')->orderByDesc('id')
                ->limit(12)
                ->get()
                ->map(fn (BankReconciliation $r) => [
                    'id' => $r->id,
                    'statement_date' => $r->statement_date->format('Y-m-d'),
                    'statement_balance' => (float) $r->statement_balance,
                    'completed_at' => $r->completed_at?->toDateTimeString(),
                    'completed_by' => $r->completer?->name,
                ])->all(),
        ];
    }

    /**
     * Save the ticks of the open reconciliation (creating it if needed) and, with
     * $complete, close it. Closing needs the statement balance to equal the cleared
     * balance (previously cleared + the lines ticked now).
     *
     * @param  array<int, int|string>  $lineIds
     *
     * @throws ValidationException
     */
    public function save(BankAccount $bankAccount, Carbon $statementDate, float $statementBalance, array $lineIds, bool $complete): BankReconciliation
    {
        return DB::transaction(function () use ($bankAccount, $statementDate, $statementBalance, $lineIds, $complete) {
            // One writer per bank account at a time.
            BankAccount::whereKey($bankAccount->id)->lockForUpdate()->first();

            $last = $this->lastCompleted($bankAccount);
            if ($last && $statementDate->toDateString() < $last->statement_date->toDateString()) {
                throw ValidationException::withMessages([
                    'statement_date' => 'Tarikh penyata mesti pada atau selepas penyesuaian terakhir ('.$last->statement_date->format('d/m/Y').'). '
                        .'(The statement date must be on or after the last reconciliation, '.$last->statement_date->format('d/m/Y').'.)',
                ]);
            }

            $reconciliation = $this->draft($bankAccount, lock: true)
                ?? new BankReconciliation(['bank_account_id' => $bankAccount->id, 'status' => 'draft']);
            $reconciliation->fill([
                'statement_date' => $statementDate->toDateString(),
                'statement_balance' => round($statementBalance, 2),
            ])->save();

            $ids = array_values(array_unique(array_map('intval', $lineIds)));
            $valid = $this->bankLines($bankAccount)
                ->whereIn('id', $ids)
                ->where(fn ($q) => $q->whereNull('bank_reconciliation_id')->orWhere('bank_reconciliation_id', $reconciliation->id))
                ->whereHas('journalEntry', fn ($e) => $e->whereDate('date', '<=', $statementDate->toDateString()))
                ->count();

            if ($valid !== count($ids)) {
                throw ValidationException::withMessages([
                    'line_ids' => 'Sesetengah baris yang ditanda bukan milik akaun ini, sudah disesuaikan, atau bertarikh selepas tarikh penyata. '
                        .'(Some ticked lines are not on this account, are already reconciled, or are dated after the statement date.)',
                ]);
            }

            JournalLine::where('bank_reconciliation_id', $reconciliation->id)->whereNotIn('id', $ids)
                ->update(['bank_reconciliation_id' => null]);
            JournalLine::whereIn('id', $ids)->update(['bank_reconciliation_id' => $reconciliation->id]);

            $cleared = round($this->previouslyCleared($bankAccount)
                + $this->signedSum($this->bankLines($bankAccount)->where('bank_reconciliation_id', $reconciliation->id)), 2);

            $reconciliation->cleared_balance = $cleared;
            $reconciliation->book_balance = round((float) $this->getBalance($bankAccount, $statementDate), 2);

            if ($complete) {
                if ((int) round($statementBalance * 100) !== (int) round($cleared * 100)) {
                    throw ValidationException::withMessages([
                        'statement_balance' => 'Perbezaan mesti sifar sebelum penyesuaian boleh diselesaikan. '
                            .'(The difference must be zero before the reconciliation can be finished.)',
                    ]);
                }
                $reconciliation->status = 'completed';
                $reconciliation->completed_at = now();
                $reconciliation->completed_by = auth()->id();
            }

            $reconciliation->save();

            return $reconciliation;
        });
    }

    /**
     * Reopen the latest completed reconciliation, keeping its ticks, so a mistake can be fixed.
     *
     * @throws ValidationException
     */
    public function reopenLatest(BankAccount $bankAccount): BankReconciliation
    {
        return DB::transaction(function () use ($bankAccount) {
            BankAccount::whereKey($bankAccount->id)->lockForUpdate()->first();

            if ($this->draft($bankAccount)) {
                throw ValidationException::withMessages([
                    'reconciliation' => 'Selesaikan atau kosongkan penyesuaian yang sedang dibuka dahulu. '
                        .'(Finish or clear the reconciliation in progress first.)',
                ]);
            }

            $last = $this->lastCompleted($bankAccount)
                ?? throw ValidationException::withMessages([
                    'reconciliation' => 'Tiada penyesuaian untuk dibuka semula. (There is no reconciliation to reopen.)',
                ]);

            $last->update(['status' => 'draft', 'completed_at' => null, 'completed_by' => null]);

            return $last;
        });
    }

    /** Throw away the reconciliation in progress and its ticks. */
    public function discardDraft(BankAccount $bankAccount): void
    {
        DB::transaction(function () use ($bankAccount) {
            BankAccount::whereKey($bankAccount->id)->lockForUpdate()->first();

            if ($draft = $this->draft($bankAccount, lock: true)) {
                JournalLine::where('bank_reconciliation_id', $draft->id)->update(['bank_reconciliation_id' => null]);
                $draft->delete();
            }
        });
    }

    /** Signed total (debit +, credit -) of the bank lines cleared by completed reconciliations. */
    public function previouslyCleared(BankAccount $bankAccount): float
    {
        return $this->signedSum($this->bankLines($bankAccount)->whereIn(
            'bank_reconciliation_id',
            BankReconciliation::where('bank_account_id', $bankAccount->id)->where('status', 'completed')->select('id')
        ));
    }

    private function draft(BankAccount $bankAccount, bool $lock = false): ?BankReconciliation
    {
        return BankReconciliation::where('bank_account_id', $bankAccount->id)
            ->where('status', 'draft')
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first();
    }

    private function lastCompleted(BankAccount $bankAccount): ?BankReconciliation
    {
        return BankReconciliation::where('bank_account_id', $bankAccount->id)
            ->where('status', 'completed')
            ->orderByDesc('statement_date')->orderByDesc('id')
            ->first();
    }

    /** Posted journal lines on the bank account's GL account (tenant-scoped through the entry). */
    private function bankLines(BankAccount $bankAccount): Builder
    {
        return JournalLine::where('account_id', $bankAccount->account_id)
            ->whereHas('journalEntry', fn ($q) => $q->where('status', 'posted'));
    }

    private function signedSum(Builder $lines): float
    {
        return round((float) $lines->sum(DB::raw("CASE WHEN type = 'debit' THEN amount ELSE -amount END")), 2);
    }
}
