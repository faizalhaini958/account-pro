<?php

namespace Tests\Feature;

use App\Exports\GeneralLedgerExport;
use App\Models\CashTransaction;
use App\Models\ChartOfAccount;
use App\Models\Customer;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Follow-ups found in Phase 2: cash-sale stock, GL export, tenant-scoped IDs, asset picker. */
class FollowUpFixesTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\AssertsBooksBalance;

    private Tenant $tenant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        TenantContext::setTenant($this->tenant);
        $this->user = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $this->tenant->id]);
        $this->user->tenants()->attach($this->tenant->id, ['is_active' => true]);
        $this->actingAs($this->user);
    }

    // --- Cash sales reduce stock ------------------------------------------------

    public function test_cash_sale_of_a_stock_product_reduces_stock_and_posts_cogs_and_void_restores_it(): void
    {
        $product = $this->stockProduct(10, 4.0);

        $sale = $this->cashSale($product, 3);
        $this->post(route('sales.cash-transactions.post', $sale))->assertSessionHas('success');

        $this->assertEquals(7, (float) $product->fresh()->current_stock);
        $this->assertEquals(12, $this->balance('5100'), '3 × 4 FIFO cost');
        $this->assertEquals(-12 + 40, $this->balance('1120'), 'inventory 40 − 12');

        $this->post(route('sales.cash-transactions.void', $sale))->assertSessionHas('success');

        $this->assertEquals(10, (float) $product->fresh()->current_stock);
        $this->assertEquals(0, $this->balance('5100'));
    }

    public function test_cash_sale_without_enough_stock_is_refused_and_stays_draft(): void
    {
        $product = $this->stockProduct(2, 4.0);
        $sale = $this->cashSale($product, 5);

        $this->post(route('sales.cash-transactions.post', $sale))->assertSessionHas('error');

        $this->assertSame('draft', $sale->fresh()->status);
        $this->assertEquals(2, (float) $product->fresh()->current_stock);
        $this->assertSame(0, JournalEntry::where('reference_type', CashTransaction::class)->count());
    }

    public function test_store_saves_the_quantity(): void
    {
        $product = $this->stockProduct(10, 4.0);

        $this->post(route('sales.cash-transactions.store'), [
            'type' => 'cash_sale', 'date' => '2026-12-11', 'description' => 'Walk-in', 'amount' => 30,
            'payment_method' => 'cash', 'product_id' => $product->id, 'quantity' => 3,
        ])->assertSessionHasNoErrors();

        $this->assertEquals(3, (float) CashTransaction::firstOrFail()->quantity);
    }

    public function test_cash_sale_rejects_fractional_product_quantity_on_create_and_edit(): void
    {
        $product = $this->stockProduct(10, 4.0);
        $details = [
            'date' => '2026-12-11', 'description' => 'Walk-in', 'amount' => 40,
            'payment_method' => 'cash', 'product_id' => $product->id, 'quantity' => 4.01,
        ];

        $this->post(route('sales.cash-transactions.store'), $details + ['type' => 'cash_sale'])
            ->assertSessionHasErrors('quantity');
        $this->assertSame(0, CashTransaction::count());

        $sale = $this->cashSale($product, 3);
        $this->put(route('sales.cash-transactions.update', $sale), $details)
            ->assertSessionHasErrors('quantity');
        $this->assertEquals(3, (float) $sale->fresh()->quantity);
    }

    // --- General ledger export -----------------------------------------------

    public function test_general_ledger_export_shows_opening_and_running_balances(): void
    {
        $this->je('2026-01-15', [['1102', 'debit', 1000], ['3100', 'credit', 1000]]);
        $this->je('2026-03-10', [['1102', 'credit', 300], ['6200', 'debit', 300]]);

        $bank = ChartOfAccount::where('code', '1102')->value('id');
        $rows = (new GeneralLedgerExport(['from' => '2026-03-01', 'to' => '2026-03-31'], null, $bank))->collection()->values();

        $this->assertStringContainsString('Opening', $rows[0][4]);
        $this->assertSame('1,000.00 DR', $rows[0][7]);
        $this->assertSame('300.00', $rows[1][6]);
        $this->assertSame('700.00 DR', $rows[1][7]);

        $capital = ChartOfAccount::where('code', '3100')->value('id');
        $capRows = (new GeneralLedgerExport(['from' => '2026-03-01'], null, $capital))->collection()->values();
        $this->assertSame('1,000.00 CR', $capRows[0][7], 'credit balances are labelled CR');
    }

    // --- Tenant-scoped IDs ---------------------------------------------------

    public function test_ids_from_another_company_are_rejected(): void
    {
        $other = Tenant::factory()->create();
        $foreignSupplier = Supplier::factory()->create(['tenant_id' => $other->id]);
        $foreignCustomer = Customer::factory()->create(['tenant_id' => $other->id]);
        $outsider = User::factory()->create();
        TenantContext::setTenant($this->tenant);

        $ownSupplier = Supplier::factory()->create(['tenant_id' => $this->tenant->id]);

        $rules = ['supplier_id' => 'tenant_exists:suppliers,id', 'customer_id' => 'tenant_exists:customers,id', 'user_id' => 'tenant_member'];

        $this->assertTrue(Validator::make(['supplier_id' => $foreignSupplier->id, 'customer_id' => $foreignCustomer->id, 'user_id' => $outsider->id], $rules)->fails());
        $errors = Validator::make(['supplier_id' => $foreignSupplier->id, 'customer_id' => $foreignCustomer->id, 'user_id' => $outsider->id], $rules)->errors();
        $this->assertTrue($errors->has('supplier_id') && $errors->has('customer_id') && $errors->has('user_id'));
        $this->assertTrue(Validator::make(['supplier_id' => $ownSupplier->id, 'user_id' => $this->user->id], $rules)->passes());

        // And through a real form.
        $this->post(route('purchase.invoices.store'), [
            'supplier_id' => $foreignSupplier->id, 'reference_number' => 'X', 'date' => '2026-12-11', 'due_date' => '2026-12-31',
            'items' => [['description' => 'x', 'quantity' => 1, 'unit_price' => 1]],
        ])->assertSessionHasErrors('supplier_id');
    }

    // --- Asset account picker ---------------------------------------------------

    public function test_asset_form_lists_fixed_asset_accounts_and_only_company_members(): void
    {
        User::factory()->create(['name' => 'Someone Else']); // another company's user
        $this->withoutVite();

        $this->get(route('assets.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('assetAccounts', fn ($accounts) => collect($accounts)->pluck('code')->contains('1202'))
                ->where('users', fn ($users) => collect($users)->pluck('id')->all() === [$this->user->id])
                ->etc());
    }

    // --- helpers -----------------------------------------------------------------

    private function stockProduct(float $qty, float $cost): Product
    {
        $product = Product::factory()->create([
            'tenant_id' => $this->tenant->id, 'type' => 'product', 'track_inventory' => true,
            'current_stock' => 0, 'purchase_cost' => $cost, 'retail_price' => 10,
            'cogs_account_id' => null, 'inventory_account_id' => null,
        ]);
        app(InventoryService::class)->stockIn($product, $qty, $cost, 'Purchase');
        $this->je('2026-01-01', [['1120', 'debit', $qty * $cost], ['3900', 'credit', $qty * $cost]]);

        return $product->fresh();
    }

    private function cashSale(Product $product, float $qty): CashTransaction
    {
        return CashTransaction::create([
            'tenant_id' => $this->tenant->id, 'number' => 'CS-T-'.uniqid(), 'type' => 'cash_sale', 'date' => '2026-12-11',
            'description' => 'Walk-in', 'amount' => 10 * $qty, 'tax_amount' => 0, 'total' => 10 * $qty,
            'payment_method' => 'cash', 'status' => 'draft', 'product_id' => $product->id, 'quantity' => $qty,
        ]);
    }

    private function je(string $date, array $lines): void
    {
        $entry = JournalEntry::create(['number' => 'T-'.uniqid(), 'date' => $date, 'status' => 'posted', 'description' => 'test']);
        foreach ($lines as [$code, $type, $amount]) {
            JournalLine::create(['journal_entry_id' => $entry->id, 'account_id' => ChartOfAccount::where('code', $code)->value('id'), 'type' => $type, 'amount' => $amount]);
        }
    }

    private function balance(string $code): float
    {
        return (float) DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('chart_of_accounts', 'chart_of_accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_entries.tenant_id', $this->tenant->id)
            ->where('journal_entries.status', 'posted')
            ->where('chart_of_accounts.code', $code)
            ->selectRaw("SUM(CASE WHEN journal_lines.type='debit' THEN amount ELSE -amount END) as b")
            ->value('b');
    }
}
