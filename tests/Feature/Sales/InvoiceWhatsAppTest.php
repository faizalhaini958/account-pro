<?php

namespace Tests\Feature\Sales;

use App\Models\Customer;
use App\Models\DocumentDelivery;
use App\Models\DocumentShare;
use App\Models\Invoice;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Sharing\DocumentShareService;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesTenantMembers;
use Tests\TestCase;

/** G2-01: "Send via WhatsApp" (wa.me link + customer link + delivery log). */
class InvoiceWhatsAppTest extends TestCase
{
    use CreatesTenantMembers;
    use RefreshDatabase;

    private Tenant $tenant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create(['name' => 'Kedai Contoh Sdn Bhd']);
        $this->user = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $this->tenant->id]);
        $this->user->tenants()->attach($this->tenant->id, ['is_active' => true]);
        TenantContext::setTenant($this->tenant);
        $this->actingAs($this->user);
    }

    public function test_opens_whatsapp_to_the_customer_mobile_with_a_fresh_link(): void
    {
        $invoice = $this->invoice(['mobile' => '012-345 6789', 'phone' => '03-1234 5678'], ['outstanding_amount' => 1234.5]);

        $response = $this->postJson(route('sales.invoices.send.whatsapp', $invoice))->assertCreated();

        $url = $response->json('url');
        $this->assertStringStartsWith('https://wa.me/60123456789?text=', $url);
        $this->assertSame('+60123456789', $response->json('number'));

        $text = $this->text($url);
        $this->assertStringContainsString('Salam Ali Trading, ini invois '.$invoice->number.' daripada Kedai Contoh Sdn Bhd berjumlah RM 1,234.50', $text);
        $this->assertStringNotContainsString('{link}', $text);
        $this->assertMatchesRegularExpression('#/d/'.DocumentShareService::TOKEN_PATTERN.'#', $text);

        // The link in the message works.
        preg_match('#/d/('.DocumentShareService::TOKEN_PATTERN.')#', $text, $m);
        $this->assertNotNull(app(DocumentShareService::class)->resolve($m[1]));

        $delivery = DocumentDelivery::firstOrFail();
        $this->assertSame('whatsapp', $delivery->channel);
        $this->assertSame('invoice', $delivery->purpose);
        $this->assertSame('opened_wa', $delivery->status);
        $this->assertSame('+60123456789', $delivery->recipient);
        $this->assertSame($this->user->id, $delivery->sent_by);
        $this->assertNotNull($delivery->sent_at);
        $this->assertSame('ms', $delivery->meta['locale']);
        $this->assertSame(DocumentShare::firstOrFail()->id, $delivery->share_id);
    }

    public function test_each_send_creates_its_own_link(): void
    {
        $invoice = $this->invoice(['mobile' => '0123456789']);

        $first = $this->text($this->postJson(route('sales.invoices.send.whatsapp', $invoice))->json('url'));
        $second = $this->text($this->postJson(route('sales.invoices.send.whatsapp', $invoice))->json('url'));

        $this->assertNotSame($first, $second);
        $this->assertSame(2, DocumentShare::count());
        $this->assertSame(2, DocumentDelivery::count());
    }

    public function test_edited_message_and_english(): void
    {
        $invoice = $this->invoice(['mobile' => '0123456789']);

        $url = $this->postJson(route('sales.invoices.send.whatsapp', $invoice), [
            'locale' => 'en',
            'message' => "Hi Ali & team 👋\nInvoice here: {link}\nThanks!",
        ])->assertCreated()->json('url');

        $text = $this->text($url);
        $this->assertMatchesRegularExpression('#^Hi Ali & team 👋\nInvoice here: http\S+/d/\S+\nThanks!$#u', $text);
        $this->assertSame('en', DocumentDelivery::firstOrFail()->meta['locale']);
    }

    public function test_link_is_appended_when_the_placeholder_was_removed(): void
    {
        $url = $this->postJson(route('sales.invoices.send.whatsapp', $this->invoice(['mobile' => '0123456789'])), [
            'message' => 'Sila semak invois.',
        ])->json('url');

        $this->assertMatchesRegularExpression('#^Sila semak invois\.\n\nhttp\S+/d/'.DocumentShareService::TOKEN_PATTERN.'$#', $this->text($url));
    }

    public function test_no_number_lets_the_user_choose_the_contact(): void
    {
        $invoice = $this->invoice(['mobile' => null, 'phone' => null]);

        $response = $this->postJson(route('sales.invoices.send.whatsapp', $invoice))->assertCreated();

        $this->assertStringStartsWith('https://wa.me/?text=', $response->json('url'));
        $this->assertNull($response->json('number'));
        $this->assertNull(DocumentDelivery::firstOrFail()->recipient);
    }

    public function test_an_empty_phone_from_the_dialog_means_choose_in_whatsapp(): void
    {
        $url = $this->postJson(route('sales.invoices.send.whatsapp', $this->invoice(['mobile' => '0123456789'])), ['phone' => ''])
            ->assertCreated()->json('url');

        $this->assertStringStartsWith('https://wa.me/?text=', $url);
    }

    public function test_a_typed_number_can_be_saved_on_the_customer(): void
    {
        $invoice = $this->invoice(['mobile' => null, 'phone' => null]);

        $url = $this->postJson(route('sales.invoices.send.whatsapp', $invoice), [
            'phone' => '+60 19 876 5432',
            'save_phone' => true,
        ])->assertCreated()->json('url');

        $this->assertStringStartsWith('https://wa.me/60198765432?text=', $url);
        $this->assertSame('+60 19 876 5432', $invoice->customer->fresh()->mobile);
        $this->assertTrue(DocumentDelivery::firstOrFail()->meta['phone_saved']);
    }

    public function test_a_typed_number_is_not_saved_unless_asked(): void
    {
        $invoice = $this->invoice(['mobile' => null, 'phone' => null]);

        $this->postJson(route('sales.invoices.send.whatsapp', $invoice), ['phone' => '019-876 5432'])->assertCreated();

        $this->assertNull($invoice->customer->fresh()->mobile);
    }

    public function test_an_unreadable_number_is_rejected(): void
    {
        $this->postJson(route('sales.invoices.send.whatsapp', $this->invoice()), ['phone' => '12345'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('phone');

        $this->assertSame(0, DocumentDelivery::count());
        $this->assertSame(0, DocumentShare::count());
    }

    public function test_saving_the_number_needs_edit_permission(): void
    {
        $this->seedRoles();
        $role = Role::where('slug', 'sales_clerk')->firstOrFail();
        $role->syncPermissionsWithAudit($role->permissions()->where('slug', '!=', 'sales.edit')->pluck('permissions.id')->all());
        $clerk = $this->memberWithRole($this->tenant, 'sales_clerk');
        $this->actingAs($clerk);

        $invoice = $this->invoice(['mobile' => null, 'phone' => null]);

        $this->getJson(route('sales.invoices.send.whatsapp.draft', $invoice))->assertOk()->assertJsonPath('can_save_phone', false);

        $this->postJson(route('sales.invoices.send.whatsapp', $invoice), ['phone' => '0198765432', 'save_phone' => true])->assertForbidden();
        $this->assertNull($invoice->customer->fresh()->mobile);
        $this->assertSame(0, DocumentDelivery::count());

        // Sending without saving is fine.
        $this->postJson(route('sales.invoices.send.whatsapp', $invoice), ['phone' => '0198765432'])->assertCreated();
    }

    public function test_draft_and_void_invoices_cannot_be_sent(): void
    {
        foreach (['draft', 'void'] as $status) {
            $this->postJson(route('sales.invoices.send.whatsapp', $this->invoice(['mobile' => '0123456789'], ['status' => $status])))
                ->assertUnprocessable();
        }

        $this->assertSame(0, DocumentDelivery::count());
        $this->assertSame(0, DocumentShare::count());
    }

    public function test_another_company_cannot_send_this_invoice(): void
    {
        $invoice = $this->invoice(['mobile' => '0123456789']);

        $other = Tenant::factory()->create();
        $outsider = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $other->id]);
        $outsider->tenants()->attach($other->id, ['is_active' => true]);
        TenantContext::setTenant($other);
        $this->actingAs($outsider);

        $this->postJson(route('sales.invoices.send.whatsapp', $invoice))->assertNotFound();
        $this->getJson(route('sales.invoices.send.whatsapp.draft', $invoice))->assertNotFound();
        $this->assertSame(0, DocumentDelivery::withoutGlobalScope('tenant')->count());
    }

    public function test_draft_gives_number_and_messages_in_both_languages(): void
    {
        $invoice = $this->invoice(['mobile' => '012-345 6789'], ['outstanding_amount' => 50]);

        $this->getJson(route('sales.invoices.send.whatsapp.draft', $invoice))
            ->assertOk()
            ->assertJsonPath('phone', '012-345 6789')
            ->assertJsonPath('number', '+60123456789')
            ->assertJsonPath('has_mobile', true)
            ->assertJsonPath('can_save_phone', true)
            ->assertJsonPath('can_send', true)
            ->assertJsonPath('messages.ms', fn ($m) => str_contains($m, 'berjumlah RM 50.00') && str_contains($m, '{link}'))
            ->assertJsonPath('messages.en', fn ($m) => str_starts_with($m, 'Hi Ali Trading, here is invoice '.$invoice->number) && str_contains($m, '{link}'));

        // Nothing is created until the user sends.
        $this->assertSame(0, DocumentShare::count());
    }

    public function test_paid_invoices_get_a_thank_you_message(): void
    {
        $invoice = $this->invoice(['mobile' => '0123456789'], ['status' => 'paid', 'paid_amount' => 100, 'outstanding_amount' => 0]);

        $text = $this->text($this->postJson(route('sales.invoices.send.whatsapp', $invoice))->assertCreated()->json('url'));

        $this->assertStringContainsString('Bayaran telah diterima', $text);
        $this->assertStringNotContainsString('RM 0.00', $text);
    }

    public function test_message_length_is_limited(): void
    {
        $this->postJson(route('sales.invoices.send.whatsapp', $this->invoice()), ['message' => str_repeat('a', 1001)])
            ->assertJsonValidationErrors('message');
    }

    public function test_invoice_page_lists_the_whatsapp_delivery(): void
    {
        $invoice = $this->invoice(['mobile' => '0123456789']);
        $this->postJson(route('sales.invoices.send.whatsapp', $invoice))->assertCreated();

        $this->get(route('sales.invoices.show', $invoice))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('deliveries.0.channel', 'whatsapp')
                ->where('deliveries.0.status', 'opened_wa')
                ->where('deliveries.0.recipient', '+60123456789'));
    }

    private function text(string $url): string
    {
        return rawurldecode(substr($url, strpos($url, '?text=') + 6));
    }

    private function invoice(array $customer = [], array $attributes = []): Invoice
    {
        $customer = Customer::factory()->create(array_merge([
            'tenant_id' => $this->tenant->id,
            'name' => 'Ali Trading',
            'phone' => null,
            'mobile' => null,
        ], $customer));

        return Invoice::factory()->create(array_merge([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customer->id,
            'status' => 'posted',
            'subtotal' => 100,
            'tax_amount' => 0,
            'total' => 100,
            'paid_amount' => 0,
            'outstanding_amount' => 100,
        ], $attributes));
    }
}
