<?php

namespace Tests\Unit\Services\Posting;

use App\Models\BankAccount;
use App\Models\Customer;
use App\Models\Receipt;
use App\Services\Posting\GLAccountResolver;
use App\Services\Posting\Rules\ReceiptPostingRule;
use Tests\TestCase;

class ReceiptPostingRuleTest extends TestCase
{
    public function test_receipt_debits_the_bank_accounts_linked_gl_account(): void
    {
        $resolver = $this->createMock(GLAccountResolver::class);
        $resolver->method('getAccountId')->with('ar_account', '1200')->willReturn(20);

        $receipt = (new Receipt())->forceFill(['amount' => 500, 'number' => 'REC-1']);
        $receipt->setRelation('bankAccount', (new BankAccount())->forceFill(['account_id' => 12]));
        $receipt->setRelation('customer', (new Customer())->forceFill(['name' => 'Customer']));

        $lines = (new ReceiptPostingRule($resolver))->getJournalLines($receipt);

        $this->assertSame(12, $lines[0]['account_id']);
        $this->assertSame(20, $lines[1]['account_id']);
        $this->assertEquals(500, $lines[0]['debit']);
        $this->assertEquals(500, $lines[1]['credit']);
    }
}
