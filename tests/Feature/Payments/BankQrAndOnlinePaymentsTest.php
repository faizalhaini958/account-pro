<?php

namespace Tests\Feature\Payments;

use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\PaymentRequest;
use App\Models\Receipt;
use App\Models\Tenant;
use App\Models\TenantPaymentAccount;
use App\Models\User;
use App\Services\Payments\ChipConnectionService;
use App\Services\Sales\InvoicePdf;
use App\Services\Sharing\DocumentShareService;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\AssertsBooksBalance;
use Tests\Concerns\CreatesTenantMembers;
use Tests\TestCase;

/** G4-06: the company's own bank QR on invoices, "Pay online" on PDFs, online payments on the invoice page. */
class BankQrAndOnlinePaymentsTest extends TestCase
{
    use AssertsBooksBalance;
    use CreatesTenantMembers;
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    private BankAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->seedRoles();
        $this->tenant = Tenant::factory()->create(['name' => 'Kedai Contoh Sdn Bhd', 'email' => 'akaun@kedaicontoh.my']);
        $this->owner = $this->memberWithRole($this->tenant, 'owner');
        $this->subscribe($this->owner);
        TenantContext::setTenant($this->tenant);
        $this->actingAs($this->owner);

        $this->bank = BankAccount::factory()->create([
            'tenant_id' => $this->tenant->id, 'account_id' => ChartOfAccount::where('code', '1102')->value('id'),
            'bank_name' => 'Maybank Islamic', 'account_number' => '562106123456', 'show_on_documents' => true,
        ]);
    }

    public function test_upload_replace_and_remove_the_bank_qr(): void
    {
        $this->post(route('accounting.bank-accounts.qr.store', $this->bank), ['qr' => UploadedFile::fake()->image('qr.png', 400, 400), 'label' => 'DuitNow QR'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $first = $this->bank->fresh()->payment_qr_path;
        Storage::disk('public')->assertExists($first);
        $this->assertSame('DuitNow QR', $this->bank->fresh()->payment_qr_label);
        $this->assertStringStartsWith('payment-qr/'.$this->tenant->id.'/', $first);

        $this->post(route('accounting.bank-accounts.qr.store', $this->bank), ['qr' => UploadedFile::fake()->image('new.jpg', 500, 500)])->assertSessionHasNoErrors();
        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($this->bank->fresh()->payment_qr_path);

        $this->delete(route('accounting.bank-accounts.qr.destroy', $this->bank))->assertSessionHas('success');
        $this->assertNull($this->bank->fresh()->payment_qr_path);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_only_reasonable_images_are_accepted_and_only_by_accounting_editors(): void
    {
        $this->post(route('accounting.bank-accounts.qr.store', $this->bank), ['qr' => UploadedFile::fake()->image('tiny.png', 50, 50)])->assertSessionHasErrors('qr');
        $this->post(route('accounting.bank-accounts.qr.store', $this->bank), ['qr' => UploadedFile::fake()->create('qr.pdf', 100, 'application/pdf')])->assertSessionHasErrors('qr');
        $this->post(route('accounting.bank-accounts.qr.store', $this->bank), ['qr' => UploadedFile::fake()->image('big.png', 400, 400)->size(3000)])->assertSessionHasErrors('qr');

        $viewer = $this->memberWithRole($this->tenant, 'viewer');
        $this->subscribe($viewer);
        $this->actingAs($viewer)->post(route('accounting.bank-accounts.qr.store', $this->bank), ['qr' => UploadedFile::fake()->image('qr.png', 400, 400)])->assertForbidden();

        $this->assertNull($this->bank->fresh()->payment_qr_path);
    }

    public function test_the_invoice_pdf_prints_the_qr_with_amount_and_reference_while_something_is_owed(): void
    {
        $this->withQr();
        $invoice = $this->invoice(1234.5);

        $html = app(InvoicePdf::class)->html($invoice, locale: 'en');
        $this->assertStringContainsString('data:image/png;base64,', $html);
        $this->assertStringContainsString('DuitNow QR', $html);
        $this->assertStringContainsString('RM 1,234.50', $html);
        $this->assertStringContainsString('reference '.$invoice->number, $html);
        $this->assertStringContainsString('562106123456', $html);
        // The old JSON-blob invoice QR is gone without a valid e-invoice: one payment QR only.
        $this->assertStringNotContainsString('e-Invoice validation (LHDN)', $html);
        $this->assertSame(1, substr_count($html, 'data:image/png;base64,'));

        $paid = $this->invoice(0, 'paid');
        $this->assertStringNotContainsString('data:image/png;base64,', app(InvoicePdf::class)->html($paid));

        BankAccount::whereKey($this->bank->id)->update(['show_on_documents' => false]);
        $this->assertStringNotContainsString('data:image/png;base64,', app(InvoicePdf::class)->html($invoice->fresh()));
    }

    public function test_pay_online_link_only_when_pay_now_is_offered(): void
    {
        $invoice = $this->invoice(100);
        $this->assertNull(InvoicePdf::payUrlFor($invoice));
        $this->assertStringNotContainsString('Pay online', app(InvoicePdf::class)->html($invoice, locale: 'en'));

        config(['features.online_payments' => true]);
        $this->connectChip();
        $url = InvoicePdf::payUrlFor($invoice);
        $this->assertStringStartsWith(url('/d/'), $url);

        $html = app(InvoicePdf::class)->html($invoice, $url, 'en');
        $this->assertStringContainsString('Pay online', $html);
        $this->assertStringContainsString($url, $html);

        // The signed-in download carries it too.
        $this->get(route('sales.invoices.pdf', $invoice))->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_the_public_page_shows_the_qr(): void
    {
        $this->withQr();
        $invoice = $this->invoice(250);
        $token = basename(app(DocumentShareService::class)->create($invoice)['url']);

        auth()->logout();
        TenantContext::clear();
        $this->get("/d/{$token}")->assertInertia(fn (Assert $page) => $page
            ->where('payment_accounts.0.qr_label', 'DuitNow QR')
            ->where('payment_accounts.0.qr_url', fn ($url) => str_contains($url, 'payment-qr/')));
    }

    public function test_record_a_held_payment_anyway_allocates_up_to_the_balance(): void
    {
        $this->connectChip();
        $invoice = $this->postedInvoice(300);
        // Customer paid RM 500 although RM 300 was asked (amount_mismatch).
        $held = $this->held($invoice, 'amount_mismatch', paidCents: 50000);

        $this->get(route('sales.invoices.show', $invoice))->assertInertia(fn (Assert $page) => $page
            ->where('onlinePayments.0.status', 'needs_review')
            ->where('onlinePayments.0.paid_amount', 500)
            ->where('onlinePayments.0.review_reason', 'amount_mismatch'));

        $this->post(route('sales.invoices.payment-requests.record', [$invoice, $held]), ['note' => 'Pelanggan bayar lebih'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $receipt = Receipt::firstOrFail();
        $this->assertEquals(500, (float) $receipt->amount);
        $this->assertSame('chip', $receipt->source);
        $this->assertSame($held->provider_purchase_id, $receipt->reference_number);
        $this->assertEquals(300, (float) $receipt->allocations()->sum('amount'), 'allocated up to the balance; the rest is customer credit');
        $this->assertSame('paid', $invoice->fresh()->status);

        $held->refresh();
        $this->assertSame('paid', $held->status);
        $this->assertSame('receipt_recorded', $held->resolution);
        $this->assertSame($this->owner->id, $held->resolved_by);
        $this->assertSame($receipt->id, $held->receipt_id);

        // Not twice.
        $this->post(route('sales.invoices.payment-requests.record', [$invoice, $held]))->assertSessionHasErrors('payment_request');
        $this->assertSame(1, Receipt::count());
    }

    public function test_mark_a_held_payment_refunded(): void
    {
        $this->connectChip();
        $invoice = $this->postedInvoice(300);
        $held = $this->held($invoice, 'invoice_paid_meanwhile');

        $this->post(route('sales.invoices.payment-requests.refunded', [$invoice, $held]), [])->assertSessionHasErrors('note');
        $this->post(route('sales.invoices.payment-requests.refunded', [$invoice, $held]), ['note' => 'Dipulangkan melalui CHIP 14/12'])->assertSessionHas('success');

        $held->refresh();
        $this->assertSame('refunded', $held->status);
        $this->assertSame('Dipulangkan melalui CHIP 14/12', $held->resolution_note);
        $this->assertSame(0, Receipt::count());

        // A request of another invoice can't be settled through this one.
        $other = $this->postedInvoice(100);
        $this->post(route('sales.invoices.payment-requests.refunded', [$other, $this->held($invoice, 'amount_mismatch')]), ['note' => 'x'])->assertNotFound();
    }

    public function test_settling_needs_sales_approve(): void
    {
        $this->connectChip();
        $invoice = $this->postedInvoice(300);
        $held = $this->held($invoice, 'amount_mismatch');

        $clerk = $this->memberWithRole($this->tenant, 'sales_clerk');
        $this->subscribe($clerk);
        $this->actingAs($clerk)->post(route('sales.invoices.payment-requests.record', [$invoice, $held]))->assertForbidden();
        $this->assertSame('needs_review', $held->fresh()->status);
    }

    private function withQr(): void
    {
        $this->post(route('accounting.bank-accounts.qr.store', $this->bank), ['qr' => UploadedFile::fake()->image('qr.png', 300, 300), 'label' => 'DuitNow QR'])
            ->assertSessionHasNoErrors();
    }

    private function connectChip(): TenantPaymentAccount
    {
        return TenantPaymentAccount::create([
            'tenant_id' => $this->tenant->id, 'provider' => 'chip', 'brand_id' => 'brand-A',
            'api_key' => 'test-chip-key-not-real-0123456789abcdef', 'api_key_last4' => 'cdef',
            'public_key' => "-----BEGIN PUBLIC KEY-----\nAAAA\n-----END PUBLIC KEY-----\n", 'status' => 'active',
            'clearing_bank_account_id' => app(ChipConnectionService::class)->ensureClearingAccount($this->tenant)->id,
        ]);
    }

    private function held(Invoice $invoice, string $reason, ?int $paidCents = null): PaymentRequest
    {
        static $seq = 0;
        $cents = (int) round((float) $invoice->total * 100);

        return PaymentRequest::create([
            'tenant_id' => $this->tenant->id, 'invoice_id' => $invoice->id,
            'payment_account_id' => TenantPaymentAccount::firstOrFail()->id,
            'provider_purchase_id' => 'purchase-held-'.(++$seq), 'amount_cents' => $cents, 'currency' => 'MYR',
            'status' => 'needs_review', 'review_reason' => $reason, 'checkout_url' => 'https://gate.chip-in.asia/p/x/',
            'expires_at' => now()->addDay(), 'paid_at' => now(), 'payment_method' => 'fpx',
            'last_payload' => ['payment' => ['amount' => $paidCents ?? $cents, 'currency' => 'MYR']],
        ]);
    }

    private function invoice(float $outstanding, string $status = 'posted'): Invoice
    {
        return Invoice::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => Customer::factory()->create(['tenant_id' => $this->tenant->id, 'email' => 'ali@pelanggan.my'])->id,
            'status' => $status, 'total' => max($outstanding, 100), 'outstanding_amount' => $outstanding,
        ])->load(['customer', 'items', 'tenant']);
    }

    private function postedInvoice(float $total): Invoice
    {
        $invoice = Invoice::factory()->create([
            'tenant_id' => $this->tenant->id, 'status' => 'draft', 'subtotal' => $total, 'tax_amount' => 0,
            'total' => $total, 'outstanding_amount' => $total,
        ]);
        $this->post(route('sales.invoices.post', $invoice))->assertSessionHas('success');

        return $invoice->fresh();
    }
}
