<?php

namespace Tests\Unit\Services\Posting;

use App\Models\BankAccount;
use App\Models\CashTransaction;
use App\Models\ChartOfAccount;
use App\Models\ExpenseCategory;
use App\Services\Posting\GLAccountResolver;
use App\Services\Posting\Rules\CashTransactionPostingRule;
use Tests\TestCase;

class CashTransactionPostingRuleTest extends TestCase
{
    public function test_cash_sale_posts_receipt_to_sales_and_tax_without_receivables(): void
    {
        $accounts = $this->createMock(GLAccountResolver::class);
        $accounts->method('getAccount')->with('1101')->willReturn((new ChartOfAccount)->forceFill(['id' => 10]));
        $accounts->method('getAccountId')->willReturnMap([
            ['sales_account', 40],
            ['tax_payable', 21],
        ]);

        $sale = (new CashTransaction)->forceFill([
            'type' => 'cash_sale', 'payment_method' => 'cash',
            'amount' => 100, 'tax_amount' => 6, 'total' => 106,
            'number' => 'CS-1', 'description' => 'Counter sale',
        ]);

        $rule = new CashTransactionPostingRule($accounts);
        $this->assertSame([
            ['account_id' => 10, 'debit' => '106.00', 'credit' => 0],
            ['account_id' => 40, 'debit' => 0, 'credit' => '100.00'],
            ['account_id' => 21, 'debit' => 0, 'credit' => '6.00'],
        ], $rule->getJournalLines($sale));
        $this->assertSame('CS-1', $rule->getReference($sale));
    }

    public function test_bank_cash_sale_uses_linked_gl_account(): void
    {
        $accounts = $this->createMock(GLAccountResolver::class);
        $accounts->method('getAccountId')->with('sales_account')->willReturn(40);

        $sale = (new CashTransaction)->forceFill([
            'type' => 'cash_sale', 'payment_method' => 'bank_transfer',
            'amount' => 50, 'tax_amount' => 0, 'total' => 50,
        ]);
        $sale->setRelation('bankAccount', (new BankAccount)->forceFill(['account_id' => 12]));

        $lines = (new CashTransactionPostingRule($accounts))->getJournalLines($sale);
        $this->assertSame(12, $lines[0]['account_id']);
        $this->assertSame(40, $lines[1]['account_id']);
    }

    public function test_cash_expense_uses_category_account_and_gross_amount(): void
    {
        $accounts = $this->createMock(GLAccountResolver::class);
        $accounts->method('getAccount')->with('1101')->willReturn((new ChartOfAccount)->forceFill(['id' => 10]));

        $expense = (new CashTransaction)->forceFill([
            'type' => 'cash_expense', 'payment_method' => 'cash',
            'amount' => 100, 'tax_amount' => 6, 'total' => 106,
        ]);
        $expense->setRelation('expenseCategory', (new ExpenseCategory)->forceFill(['account_id' => 60]));

        $this->assertSame([
            ['account_id' => 60, 'debit' => '106.00', 'credit' => 0],
            ['account_id' => 10, 'debit' => 0, 'credit' => '106.00'],
        ], (new CashTransactionPostingRule($accounts))->getJournalLines($expense));
    }

    public function test_cash_method_with_a_chosen_bank_account_posts_to_that_bank(): void
    {
        $accounts = $this->createMock(GLAccountResolver::class);
        $accounts->expects($this->never())->method('getAccount');
        $accounts->method('getAccountId')->with('sales_account')->willReturn(40);

        $sale = (new CashTransaction)->forceFill([
            'type' => 'cash_sale', 'payment_method' => 'cash',
            'amount' => 80, 'tax_amount' => 0, 'total' => 80,
        ]);
        $sale->setRelation('bankAccount', (new BankAccount)->forceFill(['account_id' => 12]));

        $lines = (new CashTransactionPostingRule($accounts))->getJournalLines($sale);
        $this->assertSame(12, $lines[0]['account_id']);
    }

    public function test_non_cash_method_without_bank_account_is_refused(): void
    {
        $accounts = $this->createMock(GLAccountResolver::class);

        $payment = (new CashTransaction)->forceFill([
            'type' => 'cash_expense', 'payment_method' => 'bank_transfer',
            'amount' => 30, 'tax_amount' => 0, 'total' => 30,
        ]);
        $payment->setRelation('bankAccount', null);

        $this->expectException(\RuntimeException::class);
        (new CashTransactionPostingRule($accounts))->getJournalLines($payment);
    }

    public function test_credit_sale_posts_the_total_to_receivables(): void
    {
        $accounts = $this->createMock(GLAccountResolver::class);
        $accounts->expects($this->never())->method('getAccount');
        $accounts->method('getAccountId')->willReturnMap([
            ['ar_account', 11],
            ['sales_account', 40],
            ['tax_payable', 21],
        ]);

        $sale = (new CashTransaction)->forceFill([
            'type' => 'cash_sale', 'payment_method' => 'credit',
            'amount' => 100, 'tax_amount' => 6, 'total' => 106,
        ]);

        $this->assertSame([
            ['account_id' => 11, 'debit' => '106.00', 'credit' => 0],
            ['account_id' => 40, 'debit' => 0, 'credit' => '100.00'],
            ['account_id' => 21, 'debit' => 0, 'credit' => '6.00'],
        ], (new CashTransactionPostingRule($accounts))->getJournalLines($sale));
    }
}
