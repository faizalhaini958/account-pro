<?php

namespace App\Services\Posting\Rules;

use App\Models\JournalEntry;
use App\Services\Posting\Contracts\PostingRuleInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * P2-14: posts an OpeningBalance version with lines computed by OpeningBalanceService,
 * or the reversal of a superseded version (same lines, debit and credit swapped).
 */
class OpeningBalancePostingRule implements PostingRuleInterface
{
    public const DESCRIPTION = 'Opening Balances';

    /**
     * @param  list<array{account_id: int, debit: string, credit: string, description?: string}>  $lines
     */
    public function __construct(
        private readonly array $lines,
        private readonly string $description = self::DESCRIPTION,
        private readonly string $reference = 'OPENING',
    ) {}

    public static function reversalOf(JournalEntry $entry): self
    {
        $lines = $entry->lines->map(fn ($line) => [
            'account_id' => $line->account_id,
            'debit' => $line->type === 'credit' ? (string) $line->amount : '0',
            'credit' => $line->type === 'debit' ? (string) $line->amount : '0',
            'description' => $line->description,
        ])->values()->all();

        return new self($lines, 'Reversal - '.$entry->description, 'REV-'.$entry->number);
    }

    public function getJournalLines(Model $transaction): array
    {
        return $this->lines;
    }

    public function getDescription(Model $transaction): string
    {
        return $this->description;
    }

    public function getReference(Model $transaction): string
    {
        return $this->reference;
    }
}
