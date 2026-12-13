<?php

namespace Tests\Feature\Sales;

use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\DocumentShare;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Sharing\DocumentShareService;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** G0-04: public, expiring, revocable invoice links. */
class DocumentShareTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create(['name' => 'Kedai Contoh Sdn Bhd']);
        $this->user = $this->memberOf($this->tenant);
        $this->actAs($this->user, $this->tenant);
    }

    public function test_a_member_creates_a_link_and_only_the_hash_is_stored(): void
    {
        $invoice = $this->invoice();

        $response = $this->postJson(route('sales.invoices.shares.store', $invoice))->assertCreated();

        $url = $response->json('url');
        $token = basename($url);
        $this->assertMatchesRegularExpression('/^'.DocumentShareService::TOKEN_PATTERN.'$/', $token);

        $share = DocumentShare::firstOrFail();
        $this->assertSame(hash('sha256', $token), $share->token_hash);
        $this->assertNotSame($token, $share->token_hash);
        $this->assertSame($this->user->id, $share->created_by);
        $this->assertCount(1, $response->json('shares'));
        $this->assertArrayNotHasKey('token_hash', $response->json('shares.0'));
    }

    public function test_a_draft_or_void_invoice_cannot_be_shared(): void
    {
        $this->postJson(route('sales.invoices.shares.store', $this->invoice(['status' => 'draft'])))->assertStatus(422);
        $this->postJson(route('sales.invoices.shares.store', $this->invoice(['status' => 'void'])))->assertStatus(422);
        $this->assertSame(0, DocumentShare::count());
    }

    public function test_a_guest_sees_the_invoice_with_private_headers(): void
    {
        BankAccount::factory()->create([
            'tenant_id' => $this->tenant->id,
            'account_id' => ChartOfAccount::where('code', '1102')->value('id'),
            'bank_name' => 'CIMB Bank',
            'account_number' => '8001234567',
            'show_on_documents' => true,
        ]);
        $invoice = $this->invoice(['outstanding_amount' => 250]);
        $url = $this->link($invoice);

        $this->asGuest();

        $this->get($url)
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Public/SharedInvoice')
                ->where('invoice.number', $invoice->number)
                ->where('invoice.outstanding_amount', 250)
                ->where('company.name', 'Kedai Contoh Sdn Bhd')
                ->where('payment_accounts.0.account_number', '8001234567')
                ->where('payment_accounts.0.holder', 'Kedai Contoh Sdn Bhd')
                ->where('locale', 'ms')
                ->where('labels.amount_due', 'Jumlah Perlu Dibayar')
                ->missing('invoice.id')
                ->missing('invoice.customer_id')
                ->missing('invoice.tenant_id'));

        $this->assertStringContainsString('no-store', $this->get($url)->headers->get('Cache-Control'));

        $this->get($url.'?lang=en')->assertInertia(fn (Assert $page) => $page
            ->where('locale', 'en')
            ->where('labels.amount_due', 'Amount due'));
    }

    public function test_a_guest_downloads_the_pdf(): void
    {
        $url = $this->link($this->invoice());
        $this->asGuest();

        $this->get($url.'/pdf')->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_every_failure_is_the_same_404(): void
    {
        $expired = $this->link($this->invoice(), now()->subMinute());
        $revoked = $this->link($this->invoice());
        DocumentShare::latest('id')->first()->update(['revoked_at' => now()]);
        $voidedInvoice = $this->invoice();
        $voided = $this->link($voidedInvoice);
        $voidedInvoice->update(['status' => 'void']);

        $this->asGuest();

        $this->get($expired)->assertNotFound();
        $this->get($revoked)->assertNotFound();
        $this->get($voided)->assertNotFound();
        $this->get($voided.'/pdf')->assertNotFound();
        $this->get('/d/'.str_repeat('a', 43))->assertNotFound();
        $this->get('/d/too-short')->assertNotFound();
    }

    public function test_a_paid_invoice_stays_viewable_as_paid(): void
    {
        $invoice = $this->invoice();
        $url = $this->link($invoice);
        $invoice->update(['status' => 'paid', 'paid_amount' => 100, 'outstanding_amount' => 0]);

        $this->asGuest();

        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('invoice.status', 'paid'));
    }

    public function test_a_link_of_an_inactive_company_is_404(): void
    {
        $url = $this->link($this->invoice());
        $this->tenant->update(['is_active' => false]);

        $this->asGuest();

        $this->get($url)->assertNotFound();
    }

    public function test_the_company_comes_from_the_link_not_the_visitor(): void
    {
        $invoice = $this->invoice();
        $url = $this->link($invoice);

        // A signed-in user of another company opens the link.
        $other = Tenant::factory()->create(['name' => 'Syarikat Lain']);
        BankAccount::factory()->create([
            'tenant_id' => $other->id,
            'account_id' => ChartOfAccount::withoutGlobalScope('tenant')->where('tenant_id', $other->id)->where('code', '1102')->value('id'),
            'account_number' => '5550001111',
            'show_on_documents' => true,
        ]);
        $this->actAs($this->memberOf($other), $other);

        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('invoice.number', $invoice->number)
            ->where('company.name', 'Kedai Contoh Sdn Bhd')
            ->where('payment_accounts', []));

        // An outsider's view counts as a customer view.
        $this->assertSame(1, DocumentShare::withoutGlobalScope('tenant')->first()->view_count);
    }

    public function test_customer_views_are_counted_but_company_members_are_not(): void
    {
        $url = $this->link($this->invoice());

        $this->get($url)->assertOk(); // the member checking their own link
        $share = DocumentShare::firstOrFail();
        $this->assertSame(0, $share->view_count);
        $this->assertNull($share->first_viewed_at);

        $this->asGuest();
        $this->get($url)->assertOk();
        $this->get($url)->assertOk();

        $share = DocumentShare::withoutGlobalScope('tenant')->firstOrFail();
        $this->assertSame(2, $share->view_count);
        $this->assertNotNull($share->first_viewed_at);
        $this->assertNotNull($share->last_viewed_at);
    }

    public function test_a_member_revokes_a_link(): void
    {
        $invoice = $this->invoice();
        $url = $this->link($invoice);
        $share = DocumentShare::firstOrFail();

        $this->delete(route('sales.invoices.shares.destroy', [$invoice, $share]))->assertSessionHas('success');
        $this->assertNotNull($share->fresh()->revoked_at);

        // The share must belong to the invoice in the URL.
        $otherInvoice = $this->invoice();
        $this->link($otherInvoice);
        $otherShare = DocumentShare::latest('id')->first();
        $this->delete(route('sales.invoices.shares.destroy', [$invoice, $otherShare]))->assertNotFound();
        $this->assertNull($otherShare->fresh()->revoked_at);

        $this->asGuest();
        $this->get($url)->assertNotFound();
    }

    public function test_another_company_cannot_revoke_or_create_links_for_this_invoice(): void
    {
        $invoice = $this->invoice();
        $this->link($invoice);
        $share = DocumentShare::firstOrFail();

        $other = Tenant::factory()->create();
        $this->actAs($this->memberOf($other), $other);

        $this->postJson(route('sales.invoices.shares.store', $invoice))->assertNotFound();
        $this->delete(route('sales.invoices.shares.destroy', [$invoice, $share]))->assertNotFound();
        $this->assertNull(DocumentShare::withoutGlobalScope('tenant')->find($share->id)->revoked_at);
    }

    public function test_link_lifetime_defaults_to_30_days_and_is_clamped(): void
    {
        $this->assertSame(30, DocumentShareService::lifetimeDays($this->tenant));

        $this->tenant->update(['settings' => ['sharing' => ['link_days' => 120]]]);
        $this->assertSame(90, DocumentShareService::lifetimeDays($this->tenant->fresh()));

        $this->tenant->update(['settings' => ['sharing' => ['link_days' => 3]]]);
        $this->assertSame(7, DocumentShareService::lifetimeDays($this->tenant->fresh()));

        $this->tenant->update(['settings' => ['sharing' => ['link_days' => 14]]]);
        TenantContext::setTenant($this->tenant->fresh());
        $this->postJson(route('sales.invoices.shares.store', $this->invoice()))->assertCreated();
        $this->assertEqualsWithDelta(
            now()->addDays(14)->timestamp,
            DocumentShare::firstOrFail()->expires_at->timestamp,
            5
        );
    }

    private function link(Invoice $invoice, $expiresAt = null): string
    {
        return TenantContext::run($this->tenant, fn () => app(DocumentShareService::class)->create($invoice, $expiresAt)['url']);
    }

    private function invoice(array $attributes = []): Invoice
    {
        return Invoice::factory()->create(array_merge([
            'tenant_id' => $this->tenant->id,
            'status' => 'posted',
            'subtotal' => 100,
            'tax_amount' => 0,
            'total' => 100,
            'paid_amount' => 0,
            'outstanding_amount' => 100,
        ], $attributes));
    }

    private function memberOf(Tenant $tenant): User
    {
        $user = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $tenant->id]);
        $user->tenants()->attach($tenant->id, ['is_active' => true]);

        return $user;
    }

    private function actAs(User $user, Tenant $tenant): void
    {
        TenantContext::setTenant($tenant);
        $this->actingAs($user);
    }

    /** A fresh visitor: no session user and no tenant context left over from setup. */
    private function asGuest(): void
    {
        auth()->logout();
        TenantContext::clear();
    }
}
