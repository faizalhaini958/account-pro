<?php

namespace App\Services;

use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Services\Posting\Contracts\PostingRuleInterface;
use App\Services\Posting\GLAccountResolver;
use App\Services\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class PostingService
{
    protected GLAccountResolver $glResolver;

    public function __construct(GLAccountResolver $glResolver)
    {
        $this->glResolver = $glResolver;
    }

    /**
     * Post a transaction to the general ledger
     * 
     * @param Model $transaction
     * @param PostingRuleInterface $rule
     * @return JournalEntry
     * @throws \Exception
     */
    public function post(Model $transaction, PostingRuleInterface $rule): JournalEntry
    {
        return DB::transaction(function () use ($transaction, $rule) {
            // Get journal lines from the rule
            $lines = $rule->getJournalLines($transaction);
            
            // Validate double-entry
            $this->validateDoubleEntry($lines);
            
            // Create journal entry
            $entry = JournalEntry::create([
                'number' => $this->generateEntryNumber(),
                'date' => $transaction->date ?? now(),
                'description' => $rule->getDescription($transaction),
                'reference_number' => $rule->getReference($transaction), // Map reference -> reference_number
                'reference_type' => $transaction->getMorphClass(), // Map source_type -> reference_type
                'reference_id' => $transaction->getKey(), // Map source_id -> reference_id
                'status' => 'posted',
                'is_system_generated' => true,
                'posted_at' => now(),
            ]);

            // Create journal lines
            foreach ($lines as $line) {
                if (!empty($line['debit']) && $line['debit'] > 0) {
                    JournalLine::create([
                        'journal_entry_id' => $entry->id,
                        'account_id' => $line['account_id'],
                        'type' => 'debit',
                        'amount' => $line['debit'],
                        'description' => $line['description'] ?? $rule->getDescription($transaction),
                    ]);
                }

                if (!empty($line['credit']) && $line['credit'] > 0) {
                    JournalLine::create([
                        'journal_entry_id' => $entry->id,
                        'account_id' => $line['account_id'],
                        'type' => 'credit',
                        'amount' => $line['credit'],
                        'description' => $line['description'] ?? $rule->getDescription($transaction),
                    ]);
                }
            }

            return $entry->fresh(['lines']);
        });
    }

    /**
     * Reverse a journal entry (for void operations)
     * 
     * @param JournalEntry $entry
     * @param string $reason
     * @param bool $voidOriginal Keep the original posted when a balancing reversal is required in reports.
     * @return JournalEntry
     */
    public function reverse(JournalEntry $entry, string $reason = 'Reversal', bool $voidOriginal = true): JournalEntry
    {
        return DB::transaction(function () use ($entry, $reason, $voidOriginal) {
            if ($voidOriginal) {
                $entry->update(['status' => 'void']);
            }

            // Create reversal entry
            $reversalEntry = JournalEntry::create([
                'number' => $this->generateEntryNumber(),
                'date' => now(),
                'description' => $reason . ' - ' . $entry->description,
                'reference_number' => 'REV-' . $entry->number,
                'status' => 'posted',
                'is_system_generated' => (bool) $entry->is_system_generated,
                'posted_at' => now(),
                'reference_type' => $entry->reference_type,
                'reference_id' => $entry->reference_id,
            ]);

            // Create reversed lines (swap debit/credit)
            foreach ($entry->lines as $line) {
                // If original was debit, new is credit
                $newType = $line->type === 'debit' ? 'credit' : 'debit';
                
                JournalLine::create([
                    'journal_entry_id' => $reversalEntry->id,
                    'account_id' => $line->account_id,
                    'description' => $line->description,
                    'type' => $newType,
                    'amount' => $line->amount,
                ]);
            }

            return $reversalEntry->fresh(['lines']);
        });
    }

    /**
     * Validate that debits equal credits
     * 
     * @param array $lines
     * @throws \Exception
     */
    protected function validateDoubleEntry(array $lines): void
    {
        // Compare in integer cents: float sums of money must not be compared directly.
        $cents = fn ($v) => (int) round(((float) ($v ?? 0)) * 100);
        $debitCents = collect($lines)->sum(fn ($l) => $cents($l['debit'] ?? 0));
        $creditCents = collect($lines)->sum(fn ($l) => $cents($l['credit'] ?? 0));
        $totalDebit = $debitCents / 100;
        $totalCredit = $creditCents / 100;

        if ($debitCents !== $creditCents) {
            throw new \Exception("Journal entry is not balanced. Debits: {$totalDebit}, Credits: {$totalCredit}");
        }
    }

    /**
     * Next JE- number from the locked, per-tenant sequence (P2-01).
     */
    protected function generateEntryNumber(): string
    {
        return app(NumberingService::class)->next('journal');
    }

    /**
     * Get GL Account Resolver
     * 
     * @return GLAccountResolver
     */
    public function getGLResolver(): GLAccountResolver
    {
        return $this->glResolver;
    }
}
