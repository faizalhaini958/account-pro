<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\CashTransaction;
use App\Models\ChartOfAccount;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\EInvoiceDocument;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\PurchaseInvoice;
use App\Models\Quotation;
use App\Models\Receipt;
use App\Models\SubscriptionPlan;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\Tenant;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesTenantMembers;
use Tests\TestCase;

/**
 * P4-07: every GET page in the app opens for a company Owner (200), and every Inertia page it
 * renders exists. Catches missing pages, missing methods and broken queries on real records.
 */
class RouteSmokeTest extends TestCase
{
    use CreatesTenantMembers;
    use RefreshDatabase;

    /** Not pages: auth flows for guests/unverified users, and file downloads with no file. */
    private const SKIP = [
        'verification.notice' => 'only for unverified users',
        'verification.verify' => 'signed link',
        'password.reset' => 'guest only',
        'password.confirm' => 'Breeze page, covered by PasswordConfirmationTest',
        'sales.receipts.evidence' => 'download; no evidence file in the fixture',
        'purchase.expenses.attachment' => 'download; no attachment in the fixture',
        'sales.cash-transactions.receipt' => 'download; no receipt file in the fixture',
        'sales.demand-letters.pdf' => 'download; no stored letter PDF in the fixture',
        'subscription.payment.success' => 'CHIP return URL; redirects without a purchase id',
        'subscription.payment.failed' => 'CHIP return URL; redirects without a purchase id',
    ];

    /** Routes that need a record in a particular state. */
    private array $routeParams = [];

    private Tenant $tenant;

    private User $owner;

    /** @var array<string, int|string> route parameter → value */
    private array $params = [];

    protected function setUp(): void
    {
        parent::setUp();
        \App\Support\Modules::save(['whatsapp_reminders' => true]);
        config(['features.online_payments' => true]); // G4-01: visit the page behind the flag too
        $this->seedRoles();
        $this->seed(\Database\Seeders\SubscriptionPlanSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->owner = $this->memberWithRole($this->tenant, 'owner');
        $this->subscribe($this->owner);
        TenantContext::setTenant($this->tenant);
        \App\Support\Modules::save(['demand_letters' => true]); // DG-10: off by default; visit its pages too
        $this->actingAs($this->owner);
        $this->buildFixture();
        TenantContext::clear();
    }

    private function buildFixture(): void
    {
        $t = ['tenant_id' => $this->tenant->id];
        $today = now()->toDateString();
        $asset = ChartOfAccount::where('type', 'asset')->firstOrFail();

        $customer = Customer::factory()->create($t);
        $supplier = Supplier::factory()->create($t);
        $product = Product::create($t + ['name' => 'Kopi', 'type' => 'product', 'retail_price' => 10, 'purchase_cost' => 4]);
        $productCategory = ProductCategory::create($t + ['name' => 'Minuman']);
        $bank = BankAccount::factory()->create($t + ['account_id' => $asset->id]);
        $invoice = Invoice::factory()->create($t + ['customer_id' => $customer->id, 'status' => 'posted', 'total' => 100, 'outstanding_amount' => 100]);
        $quotation = Quotation::create($t + ['number' => 'QT-1', 'date' => $today, 'customer_id' => $customer->id]);
        $receipt = Receipt::create($t + ['number' => 'RCP-1', 'date' => $today, 'customer_id' => $customer->id, 'bank_account_id' => $bank->id, 'amount' => 10, 'payment_method' => 'Cash']);
        $creditNote = CreditNote::create($t + ['number' => 'CN-1', 'date' => $today, 'customer_id' => $customer->id]);
        $demandLetter = \App\Models\DemandLetter::create($t + ['number' => 'LOD-2026-0001', 'customer_id' => $customer->id,
            'issued_on' => $today, 'deadline_on' => $today, 'amount' => 100, 'invoices' => [], 'details' => [], 'locale' => 'ms', 'pdf_path' => 'x.pdf']);
        $deliveryOrder = DeliveryOrder::create($t + ['number' => 'DO-1', 'date' => $today, 'customer_id' => $customer->id]);
        $purchase = PurchaseInvoice::factory()->create($t + ['supplier_id' => $supplier->id]);
        $payment = SupplierPayment::create($t + ['number' => 'PV-1', 'date' => $today, 'supplier_id' => $supplier->id, 'amount' => 5, 'payment_method' => 'Cash', 'bank_account_id' => $bank->id]);
        $expenseCategory = ExpenseCategory::create($t + ['name' => 'Utiliti', 'account_id' => ChartOfAccount::where('type', 'expense')->value('id')]);
        $expense = Expense::create($t + ['number' => 'EXP-1', 'date' => $today, 'description' => 'Elektrik', 'amount' => 50, 'payment_method' => 'Cash', 'expense_category_id' => $expenseCategory->id]);
        $cash = CashTransaction::create($t + ['number' => 'CT-1', 'date' => $today, 'type' => 'cash_sale', 'description' => 'Jualan tunai', 'amount' => 10, 'total' => 10]);
        $journal = JournalEntry::factory()->create($t);
        $assetCategory = AssetCategory::create($t + ['code' => 'IT', 'name' => 'Komputer']);
        $fixedAsset = Asset::create($t + ['asset_code' => 'AST-1', 'name' => 'Laptop', 'category_id' => $assetCategory->id,
            'purchase_date' => $today, 'purchase_cost' => 3000, 'useful_life_months' => 36, 'current_book_value' => 3000]);
        $document = EInvoiceDocument::create($t + ['invoice_id' => $invoice->id, 'document_type' => 'invoice', 'status' => 'prepared', 'einvoice_data' => []]);
        $auditLog = AuditLog::create($t + ['action' => 'created', 'model_type' => Invoice::class, 'model_id' => $invoice->id, 'user_id' => $this->owner->id]);
        $member = $this->memberWithRole($this->tenant, 'viewer');
        $payment_ = Transaction::create(['user_id' => $this->owner->id, 'plan_id' => SubscriptionPlan::value('id'), 'gateway' => 'chip',
            'transaction_id' => 'pay-1', 'amount' => 49, 'currency' => 'MYR', 'status' => 'success', 'paid_at' => now()]);

        $this->params = [
            'asset' => $fixedAsset->id, 'auditLog' => $auditLog->id, 'bankAccount' => $bank->id, 'bank_account' => $bank->id,
            'cashTransaction' => $cash->id, 'cash_transaction' => $cash->id, 'category' => $productCategory->id,
            'chartOfAccount' => $asset->id, 'company' => $this->tenant->id, 'creditNote' => $creditNote->id,
            'credit_note' => $creditNote->id, 'customer' => $customer->id, 'deliveryOrder' => $deliveryOrder->id,
            'delivery_order' => $deliveryOrder->id, 'demandLetter' => $demandLetter->id, 'document' => $document->id, 'expense' => $expense->id,
            'expense_category' => $expenseCategory->id, 'invoice' => $invoice->id, 'journal' => $journal->id,
            'product' => $product->id, 'purchaseInvoice' => $purchase->id, 'quotation' => $quotation->id,
            'receipt' => $receipt->id, 'supplier' => $supplier->id, 'supplierPayment' => $payment->id,
            'transaction' => $payment_->id, 'user' => $member->id,
        ];
        // Asset categories use {category} too, but are AssetCategory records.
        $this->params['assets.category'] = $assetCategory->id;
        // Only drafts can be edited.
        $this->routeParams['sales.invoices.edit'] = ['invoice' => Invoice::factory()->create($t + ['customer_id' => $customer->id, 'status' => 'draft'])->id];
    }

    public function test_every_get_page_opens_for_an_owner(): void
    {
        $failures = [];
        $checked = 0;

        foreach (Route::getRoutes() as $route) {
            $name = (string) $route->getName();

            if (! in_array('GET', $route->methods(), true)
                || ! in_array('auth', $route->gatherMiddleware(), true)
                || Str::startsWith($name, 'admin.')
                || array_key_exists($name, self::SKIP)
                || $route->getActionName() === '\\Illuminate\\Routing\\RedirectController') {
                continue;
            }

            $url = $this->urlFor($route);
            if ($url === null) {
                $failures[] = "{$name}: no fixture for a route parameter ({$route->uri()})";

                continue;
            }

            TenantContext::clear();
            $response = $this->actingAs($this->owner)->get($url);
            $checked++;

            if ($response->getStatusCode() !== 200) {
                $detail = $response->exception ? ' — '.Str::limit($response->exception->getMessage(), 160) : '';
                $failures[] = "{$name} ({$url}) → {$response->getStatusCode()}{$detail}";

                continue;
            }

            $component = $this->inertiaComponent($response);
            if ($component !== null && ! file_exists(resource_path("js/Pages/{$component}.tsx"))) {
                $failures[] = "{$name}: renders missing page {$component}";
            }
        }

        $this->assertGreaterThan(70, $checked, 'the route walk found too few pages');
        $this->assertSame([], $failures, "Pages that do not open for an Owner:\n".implode("\n", $failures));
    }

    public function test_admin_pages_open_for_a_super_admin(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $this->tenant->id]);
        $failures = [];

        foreach (Route::getRoutes() as $route) {
            $name = (string) $route->getName();
            if (! Str::startsWith($name, 'admin.') || ! in_array('GET', $route->methods(), true) || $route->parameterNames() !== []) {
                continue;
            }

            $status = $this->actingAs($admin)->get('/'.ltrim($route->uri(), '/'))->getStatusCode();
            if ($status !== 200) {
                $failures[] = "{$name} → {$status}";
            }
        }

        $this->assertSame([], $failures, "Admin pages that do not open:\n".implode("\n", $failures));
    }

    private function urlFor(RoutingRoute $route): ?string
    {
        $missing = false;
        $uri = preg_replace_callback('/\{(\w+)\??\}/', function ($m) use ($route, &$missing) {
            $override = $this->routeParams[(string) $route->getName()][$m[1]] ?? null;
            if ($override !== null) {
                return (string) $override;
            }

            $key = $m[1] === 'category' && Str::startsWith((string) $route->getName(), 'assets.') ? 'assets.category' : $m[1];
            if (! array_key_exists($key, $this->params)) {
                $missing = true;

                return '0';
            }

            return (string) $this->params[$key];
        }, $route->uri());

        return $missing ? null : '/'.ltrim($uri, '/');
    }

    private function inertiaComponent($response): ?string
    {
        try {
            $page = $response->viewData('page');
        } catch (\Throwable) {
            return null; // not an Inertia page (PDF, CSV, JSON)
        }

        return is_array($page) ? ($page['component'] ?? null) : null;
    }
}
