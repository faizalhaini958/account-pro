<?php

namespace Tests\Feature\Sales;

use App\Models\BankAccount;
use App\Models\CashTransaction;
use App\Models\ChartOfAccount;
use App\Models\Customer;
use App\Models\JournalLine;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Posting\GLAccountResolver;
use App\Services\Sales\CustomerLedger;
use App\Services\Sales\CustomerStatementBuilder;
use App\Services\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A cash receipt sold on credit (hutang), tracked until the customer has paid it off. */
class CashReceiptCreditTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\AssertsBooksBalance;

    private Tenant $tenant;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        TenantContext::setTenant($this->tenant);
        $user = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $this->tenant->id]);
        $user->tenants()->attach($this->tenant->id, ['is_active' => true]);
        $this->actingAs($user);

        $this->customer = Customer::create(['tenant_id' => $this->tenant->id, 'name' => 'Pak Ali', 'code' => 'C-1', 'is_active' => true]);
    }

    public function test_a_credit_sale_posts_to_receivables_and_is_paid_off_in_parts(): void
    {
        $sale = $this->confirmedCreditSale(100);
        $ar = app(GLAccountResolver::class)->getAccountId('ar_account');

        $this->assertNull($sale->bank_account_id);
        $this->assertSame('unpaid', $sale->payment_status);
        $this->assertEquals(100, $sale->balance_due);
        $this->assertEquals(100, JournalLine::where('journal_entry_id', $sale->journal_entry_id)
            ->where('account_id', $ar)->where('type', 'debit')->value('amount'));

        // Part paid in cash, the rest by transfer.
        $this->recordPayment($sale, ['amount' => 40, 'payment_method' => 'cash'])->assertSessionHas('success');
        $sale->refresh();
        $this->assertSame('partial', $sale->payment_status);
        $this->assertEquals(60, $sale->balance_due);

        $bank = BankAccount::factory()->create([
            'tenant_id' => $this->tenant->id,
            'account_id' => ChartOfAccount::where('code', '1102')->value('id'),
        ]);
        $this->recordPayment($sale, ['amount' => 60, 'payment_method' => 'bank_transfer', 'bank_account_id' => $bank->id])
            ->assertSessionHas('success');
        $sale->refresh();
        $this->assertSame('paid', $sale->payment_status);
        $this->assertEquals(0, $sale->balance_due);

        $payment = $sale->payments->last();
        $this->assertEquals(60, JournalLine::where('journal_entry_id', $payment->journal_entry_id)
            ->where('account_id', $ar)->where('type', 'credit')->value('amount'));

        $this->assertSame(0, CashTransaction::outstandingCredit()->count());
    }

    public function test_a_payment_cannot_exceed_the_balance(): void
    {
        $sale = $this->confirmedCreditSale(50);

        $this->recordPayment($sale, ['amount' => 50.01, 'payment_method' => 'cash'])->assertSessionHas('error');

        $this->assertCount(0, $sale->payments()->get());
        $this->assertEquals(50, $sale->fresh()->balance_due);
    }

    public function test_receipt_form_shows_credit_sales_separately_from_invoices(): void
    {
        $sale = $this->confirmedCreditSale(100);
        $this->recordPayment($sale, ['amount' => 40, 'payment_method' => 'cash'])->assertSessionHas('success');

        $this->getJson(route('sales.customers.outstanding-invoices', $this->customer))
            ->assertOk()->assertExactJson([]);
        $this->getJson(route('sales.customers.outstanding-credit-sales', $this->customer))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.number', $sale->number)
            ->assertJsonPath('0.balance_due', 60);
    }

    public function test_voiding_a_payment_makes_the_amount_owed_again(): void
    {
        $sale = $this->confirmedCreditSale(80);
        $this->recordPayment($sale, ['amount' => 80, 'payment_method' => 'cash']);
        $payment = $sale->payments()->firstOrFail();

        $this->post(route('sales.cash-transactions.payments.void', [$sale, $payment]))->assertSessionHas('success');

        $this->assertSame('void', $payment->fresh()->status);
        $this->assertEquals(80, $sale->fresh()->balance_due);
        $this->assertSame('unpaid', $sale->fresh()->payment_status);
    }

    public function test_a_credit_sale_with_payments_cannot_be_voided(): void
    {
        $sale = $this->confirmedCreditSale(30);
        $this->recordPayment($sale, ['amount' => 10, 'payment_method' => 'cash']);

        $this->post(route('sales.cash-transactions.void', $sale))->assertSessionHas('error');
        $this->assertSame('posted', $sale->fresh()->status);
    }

    public function test_credit_needs_a_customer_and_is_only_for_receipts(): void
    {
        $base = ['date' => '2026-12-15', 'description' => 'Barang', 'amount' => 10, 'payment_method' => 'credit'];

        $this->post(route('sales.cash-transactions.store'), $base + ['type' => 'cash_sale'])
            ->assertSessionHasErrors('customer_id');
        $this->post(route('sales.cash-transactions.store'), $base + ['type' => 'cash_expense', 'customer_id' => $this->customer->id])
            ->assertSessionHasErrors('payment_method');

        $this->assertSame(0, CashTransaction::count());
    }

    public function test_payments_are_refused_on_a_sale_that_is_not_on_credit(): void
    {
        $this->post(route('sales.cash-transactions.store'), [
            'type' => 'cash_sale', 'date' => '2026-12-15', 'description' => 'Tunai', 'amount' => 20, 'payment_method' => 'cash',
        ])->assertSessionHasNoErrors();
        $sale = CashTransaction::latest('id')->firstOrFail();
        $this->post(route('sales.cash-transactions.post', $sale))->assertSessionHas('success');

        $this->recordPayment($sale, ['amount' => 5, 'payment_method' => 'cash'])->assertSessionHas('error');
    }

    public function test_credit_sales_and_their_payments_are_on_the_customer_statement_and_aging(): void
    {
        $sale = $this->confirmedCreditSale(100);
        $this->recordPayment($sale, ['amount' => 30, 'payment_method' => 'cash']);
        $ledger = app(CustomerLedger::class);

        $this->assertSame(70.0, $ledger->balanceAsOf($this->customer, CarbonImmutable::parse('2026-12-31')));
        $this->assertSame(100.0, $ledger->balanceAsOf($this->customer, CarbonImmutable::parse('2026-12-15')), 'payment dated the 16th');

        $statement = app(CustomerStatementBuilder::class)->build(
            $this->customer, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-31'),
        );
        $this->assertSame(['credit_sale', 'credit_payment'], array_column($statement['lines'], 'type'));
        $this->assertSame($sale->id, $statement['lines'][1]['source_id']);
        $this->assertSame($sale->number, $statement['lines'][1]['number']);
        $this->assertSame(100.0, $statement['summary']['invoiced']);
        $this->assertSame(30.0, $statement['summary']['received']);
        $this->assertSame(70.0, $statement['summary']['closing']);
        $this->assertSame(70.0, $statement['open_items'][0]['outstanding']);

        // Due on the day of the sale: 31 days later it is in the 31-60 bucket.
        $row = $ledger->aging(null, CarbonImmutable::parse('2027-01-15'))['customers'][0];
        $this->assertSame($this->customer->id, $row['id']);
        $this->assertSame('credit_sale', $row['invoices'][0]['type']);
        $this->assertSame(70.0, $row['buckets']['31_60']);
        $this->assertSame(70.0, $row['total']);
        $this->assertSame(0.0, $row['unapplied']);
    }

    public function test_a_paid_off_credit_sale_leaves_nothing_owed(): void
    {
        $sale = $this->confirmedCreditSale(40);
        $this->recordPayment($sale, ['amount' => 40, 'payment_method' => 'cash']);

        $this->assertSame([], app(CustomerLedger::class)->aging(null, CarbonImmutable::parse('2026-12-31'))['customers']);
    }

    private function confirmedCreditSale(float $amount): CashTransaction
    {
        $this->post(route('sales.cash-transactions.store'), [
            'type' => 'cash_sale',
            'date' => '2026-12-15',
            'description' => 'Jualan hutang',
            'amount' => $amount,
            'payment_method' => 'credit',
            'customer_id' => $this->customer->id,
        ])->assertSessionHasNoErrors();

        $sale = CashTransaction::latest('id')->firstOrFail();
        $this->post(route('sales.cash-transactions.post', $sale))->assertSessionHas('success');

        return $sale->fresh();
    }

    private function recordPayment(CashTransaction $sale, array $data)
    {
        return $this->post(route('sales.cash-transactions.payments.store', $sale), $data + ['date' => '2026-12-16']);
    }
}
