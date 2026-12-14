<?php

namespace Tests\Feature\Sales;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Sales\InvoicePdf;
use App\Services\Sharing\DocumentShareService;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** G0-03: documents follow the customer's language, else the company's, else BM. */
class DocumentLanguageTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::factory()->create(['name' => 'Kedai Contoh Sdn Bhd']);
        TenantContext::setTenant($this->tenant);
        $user = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $this->tenant->id]);
        $user->tenants()->attach($this->tenant->id, ['is_active' => true]);
        $this->actingAs($user);
    }

    public function test_a_bm_customer_gets_a_malay_invoice(): void
    {
        $html = app(InvoicePdf::class)->html($this->invoice(null));

        $this->assertStringContainsString('Invois', $html);
        $this->assertStringContainsString('Jumlah Perlu Dibayar', $html);
        $this->assertStringContainsString('Pelanggan', $html);
        $this->assertStringContainsString('Dijana pada', $html);
        $this->assertStringNotContainsString('Amount Due', $html);
    }

    public function test_an_english_customer_gets_an_english_invoice(): void
    {
        $html = app(InvoicePdf::class)->html($this->invoice('en'));

        $this->assertStringContainsString('Invoice #', $html);
        $this->assertStringContainsString('Amount Due', $html);
        $this->assertStringContainsString('Generated on', $html);
        $this->assertStringNotContainsString('Jumlah Perlu Dibayar', $html);
    }

    public function test_company_default_and_explicit_choice(): void
    {
        $this->tenant->update(['settings' => ['document_locale' => 'en']]);
        $invoice = $this->invoice(null);
        $this->assertStringContainsString('Amount Due', app(InvoicePdf::class)->html($invoice));

        // The customer's own choice beats the company's; an explicit language beats both.
        $bm = $this->invoice('ms');
        $this->assertStringContainsString('Jumlah Perlu Dibayar', app(InvoicePdf::class)->html($bm));
        $this->assertStringContainsString('Amount Due', app(InvoicePdf::class)->html($bm, locale: 'en'));
        $this->assertStringContainsString('Jumlah Perlu Dibayar', app(InvoicePdf::class)->html($bm, locale: 'xx'), 'unknown languages are ignored');
    }

    public function test_rendering_restores_the_app_locale(): void
    {
        app()->setLocale('en');
        app(InvoicePdf::class)->html($this->invoice(null));
        $this->assertSame('en', app()->getLocale());
    }

    public function test_the_customer_link_opens_in_the_customer_language(): void
    {
        $en = $this->invoice('en');
        $bm = $this->invoice(null);
        $enToken = basename(app(DocumentShareService::class)->create($en)['url']);
        $bmToken = basename(app(DocumentShareService::class)->create($bm)['url']);

        auth()->logout();
        TenantContext::clear();

        $this->get("/d/{$enToken}")->assertInertia(fn (Assert $page) => $page->where('locale', 'en')->where('labels.invoice', 'Invoice'));
        $this->get("/d/{$bmToken}")->assertInertia(fn (Assert $page) => $page->where('locale', 'ms')->where('labels.invoice', 'Invois'));
        $this->get("/d/{$enToken}?lang=ms")->assertInertia(fn (Assert $page) => $page->where('locale', 'ms'));
        $this->get("/d/{$enToken}/pdf?lang=ms")->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_signed_in_download_accepts_a_language(): void
    {
        $invoice = $this->invoice(null);

        $this->get(route('sales.invoices.pdf', $invoice))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->get(route('sales.invoices.pdf', ['invoice' => $invoice, 'lang' => 'en']))->assertOk();
    }

    private function invoice(?string $customerLocale): Invoice
    {
        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'preferred_locale' => $customerLocale]);

        return Invoice::factory()->create([
            'tenant_id' => $this->tenant->id, 'customer_id' => $customer->id, 'status' => 'posted',
            'subtotal' => 500, 'total' => 500, 'outstanding_amount' => 500, 'due_date' => now()->addDays(30),
        ]);
    }
}
