<?php

namespace Tests\Feature\Payments;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\PaymentRequest;
use App\Models\Tenant;
use App\Models\TenantPaymentAccount;
use App\Services\Payments\ChipConnectionService;
use App\Services\Sharing\DocumentShareService;
use App\Services\TenantContext;
use App\Support\Modules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** G4-03: Pay now on the public invoice page (DG-2: full outstanding; DG-5: 24 h purchases). */
class PayNowTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Customer $customer;

    private TenantPaymentAccount $account;

    private int $purchases = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.online_payments' => true]);
        $this->travelTo(now()->setDate(2026, 12, 14)->setTime(10, 0));

        $this->tenant = Tenant::factory()->create(['name' => 'Kedai Contoh Sdn Bhd', 'email' => 'akaun@kedaicontoh.my']);
        TenantContext::setTenant($this->tenant);
        $this->customer = Customer::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Ali Trading', 'company_name' => null, 'email' => 'ali@pelanggan.my']);
        $this->account = TenantPaymentAccount::create([
            'tenant_id' => $this->tenant->id, 'provider' => 'chip', 'brand_id' => 'brand-1', 'api_key' => 'test-chip-key-not-real-0123456789abcdef',
            'api_key_last4' => 'cdef', 'public_key' => "-----BEGIN PUBLIC KEY-----\nAAAA\n-----END PUBLIC KEY-----\n", 'status' => 'active',
        ]);

        Http::fake(['gate.chip-in.asia/api/v1/purchases/' => function () {
            $this->purchases++;

            return Http::response(['id' => "purchase-{$this->purchases}", 'checkout_url' => "https://gate.chip-in.asia/p/purchase-{$this->purchases}/", 'status' => 'created'], 201);
        }]);
    }

    public function test_pay_now_sends_the_customer_to_chip_for_the_full_outstanding_amount(): void
    {
        $invoice = $this->invoice(1234.5);
        $token = $this->link($invoice);
        $this->asGuest();

        $this->get("/d/{$token}")->assertInertia(fn (Assert $page) => $page
            ->component('Public/SharedInvoice')
            ->where('pay_url', route('public.documents.pay', ['token' => $token, 'lang' => 'ms']))
            ->where('payment_state', null));

        $this->post("/d/{$token}/pay")->assertRedirect('https://gate.chip-in.asia/p/purchase-1/');

        $request = PaymentRequest::withoutGlobalScope('tenant')->firstOrFail();
        $this->assertSame(123450, $request->amount_cents);
        $this->assertSame('created', $request->status);
        $this->assertSame('purchase-1', $request->provider_purchase_id);
        $this->assertSame($this->account->id, $request->payment_account_id);
        $this->assertSame('2026-12-15 10:00:00', $request->expires_at->format('Y-m-d H:i:s'));

        Http::assertSent(fn (Request $r) => $r['brand_id'] === 'brand-1'
            && $r['purchase']['products'][0]['price'] === 123450
            && $r['purchase']['products'][0]['name'] === 'Invois '.$invoice->number
            && $r['purchase']['currency'] === 'MYR'
            && $r['reference'] === $invoice->number
            && $r['client']['email'] === 'ali@pelanggan.my'
            && $r['due'] === now()->addDay()->getTimestamp()
            && $r['success_callback'] === route('webhooks.chip.tenant', $this->account->uuid)
            && str_contains($r['success_redirect'], "/d/{$token}?") && str_contains($r['success_redirect'], 'payment=return')
            && str_contains($r['failure_redirect'], 'payment=failed'));
    }

    public function test_an_open_purchase_is_reused_and_a_new_amount_or_expiry_makes_a_new_one(): void
    {
        $invoice = $this->invoice(500);
        $token = $this->link($invoice);
        $this->asGuest();

        $this->post("/d/{$token}/pay")->assertRedirect('https://gate.chip-in.asia/p/purchase-1/');
        $this->post("/d/{$token}/pay")->assertRedirect('https://gate.chip-in.asia/p/purchase-1/');
        $this->assertSame(1, $this->purchases);

        // A part payment came in by bank transfer: the old amount is no longer offered.
        Invoice::withoutGlobalScope('tenant')->whereKey($invoice->id)->update(['outstanding_amount' => 300, 'status' => 'partial']);
        $this->post("/d/{$token}/pay")->assertRedirect('https://gate.chip-in.asia/p/purchase-2/');
        $statuses = PaymentRequest::withoutGlobalScope('tenant')->orderBy('id')->pluck('status', 'provider_purchase_id')->all();
        $this->assertSame(['purchase-1' => 'cancelled', 'purchase-2' => 'created'], $statuses);
        $this->assertSame(30000, PaymentRequest::withoutGlobalScope('tenant')->where('provider_purchase_id', 'purchase-2')->value('amount_cents'));

        // Close to expiry: a fresh purchase rather than one the customer can't finish.
        $this->travelTo(now()->addHours(24)->subMinutes(10));
        $this->post("/d/{$token}/pay")->assertRedirect('https://gate.chip-in.asia/p/purchase-3/');
    }

    public function test_no_button_when_not_payable(): void
    {
        $paid = $this->invoice(0, ['status' => 'paid']);
        $this->assertNoPayButton($this->link($paid));

        $open = $this->invoice(100);
        $token = $this->link($open);

        config(['features.online_payments' => false]);
        $this->assertNoPayButton($token);
        config(['features.online_payments' => true]);

        Modules::save(['online_payments' => false]);
        $this->assertNoPayButton($token);
        Modules::save(['online_payments' => true]);

        TenantContext::setTenant($this->tenant);
        app(ChipConnectionService::class)->disconnect($this->account);
        $this->assertNoPayButton($token);
        $this->post("/d/{$token}/pay")->assertRedirect(route('public.documents.show', ['token' => $token, 'payment' => 'unavailable', 'lang' => 'ms']));
        $this->assertSame(0, $this->purchases);
    }

    public function test_payer_email_falls_back_to_the_company_and_is_required(): void
    {
        $this->customer->update(['email' => null]);
        $token = $this->link($this->invoice(100));
        $this->asGuest();

        $this->post("/d/{$token}/pay");
        Http::assertSent(fn (Request $r) => $r['client']['email'] === 'akaun@kedaicontoh.my');

        $this->tenant->update(['email' => null]);
        $this->assertNoPayButton($token);
    }

    public function test_chip_failure_and_a_void_invoice(): void
    {
        $invoice = $this->invoice(100);
        $token = $this->link($invoice);
        $this->asGuest();

        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['gate.chip-in.asia/*' => Http::response([], 500)]);
        $this->post("/d/{$token}/pay")->assertRedirect(route('public.documents.show', ['token' => $token, 'payment' => 'error', 'lang' => 'ms']));
        $this->assertSame(0, PaymentRequest::withoutGlobalScope('tenant')->count());
        $this->get("/d/{$token}?payment=error")->assertInertia(fn (Assert $page) => $page->where('payment_state', 'error'));

        Invoice::withoutGlobalScope('tenant')->whereKey($invoice->id)->update(['status' => 'void']);
        $this->post("/d/{$token}/pay")->assertNotFound();
    }

    public function test_the_page_says_paid_only_once_the_webhook_recorded_it(): void
    {
        $invoice = $this->invoice(100);
        $token = $this->link($invoice);
        $this->asGuest();
        $this->post("/d/{$token}/pay");

        // Back from CHIP: the redirect alone proves nothing.
        $this->get("/d/{$token}?payment=return")->assertInertia(fn (Assert $page) => $page->where('payment_state', 'confirming'));
        $this->get("/d/{$token}?payment=failed")->assertInertia(fn (Assert $page) => $page->where('payment_state', 'failed'));

        PaymentRequest::withoutGlobalScope('tenant')->update(['status' => 'paid', 'paid_at' => now()]);
        $this->get("/d/{$token}?payment=return")->assertInertia(fn (Assert $page) => $page->where('payment_state', 'paid'));
    }

    public function test_disconnecting_cancels_open_purchases(): void
    {
        $token = $this->link($this->invoice(100));
        $this->asGuest();
        $this->post("/d/{$token}/pay");

        TenantContext::setTenant($this->tenant);
        app(ChipConnectionService::class)->disconnect($this->account);

        $this->assertSame('cancelled', PaymentRequest::withoutGlobalScope('tenant')->value('status'));
    }

    public function test_pay_is_throttled_per_link(): void
    {
        $token = $this->link($this->invoice(100));
        $this->asGuest();

        for ($i = 0; $i < 10; $i++) {
            $this->post("/d/{$token}/pay")->assertRedirect();
        }
        $this->post("/d/{$token}/pay")->assertStatus(429);
        $this->assertSame(1, $this->purchases, 'the open purchase was reused every time');
    }

    private function assertNoPayButton(string $token): void
    {
        $this->asGuest();
        $this->get("/d/{$token}")->assertOk()->assertInertia(fn (Assert $page) => $page->where('pay_url', null));
    }

    private function invoice(float $outstanding, array $attributes = []): Invoice
    {
        TenantContext::setTenant($this->tenant);

        return Invoice::factory()->create($attributes + [
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,
            'status' => 'posted',
            'total' => max($outstanding, 100),
            'outstanding_amount' => $outstanding,
        ]);
    }

    private function link(Invoice $invoice): string
    {
        TenantContext::setTenant($this->tenant);

        return basename(app(DocumentShareService::class)->create($invoice)['url']);
    }

    private function asGuest(): void
    {
        auth()->logout();
        TenantContext::clear();
    }
}
