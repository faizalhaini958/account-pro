<?php

namespace Tests\Feature\Payments;

use App\Mail\OnlinePaymentReceiptMail;
use App\Models\ChartOfAccount;
use App\Models\DocumentDelivery;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\PaymentRequest;
use App\Models\Receipt;
use App\Models\Tenant;
use App\Models\TenantPaymentAccount;
use App\Models\User;
use App\Notifications\OnlinePaymentNeedsReviewNotification;
use App\Notifications\OnlinePaymentReceivedNotification;
use App\Services\Payments\ChipConnectionService;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\AssertsBooksBalance;
use Tests\Concerns\CreatesTenantMembers;
use Tests\TestCase;

/** G4-04: CHIP callback → receipt, idempotent, signature mandatory, DG-4 review holds. */
class ChipWebhookTest extends TestCase
{
    use AssertsBooksBalance;
    use CreatesTenantMembers;
    use RefreshDatabase;

    private \OpenSSLAsymmetricKey $privateKey;

    private Tenant $tenant;

    private User $owner;

    private TenantPaymentAccount $account;

    private Invoice $invoice;

    private PaymentRequest $request;

    /** What CHIP answers on GET /purchases/{id}/ */
    private array $purchase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Notification::fake();
        $this->seedRoles();
        $this->travelTo(now()->setDate(2026, 12, 14)->setTime(10, 0));

        $this->privateKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->tenant = Tenant::factory()->create(['name' => 'Kedai Contoh Sdn Bhd', 'email' => 'akaun@kedaicontoh.my']);
        $this->owner = $this->memberWithRole($this->tenant, 'owner');
        $this->subscribe($this->owner);
        TenantContext::setTenant($this->tenant);

        $this->account = TenantPaymentAccount::create([
            'tenant_id' => $this->tenant->id, 'provider' => 'chip', 'brand_id' => 'brand-A',
            'api_key' => 'test-chip-key-not-real-0123456789abcdef', 'api_key_last4' => 'cdef',
            'public_key' => openssl_pkey_get_details($this->privateKey)['key'], 'status' => 'active',
            'clearing_bank_account_id' => app(ChipConnectionService::class)->ensureClearingAccount($this->tenant)->id,
        ]);

        $this->invoice = $this->postedInvoice(1234.50);
        $this->request = PaymentRequest::create([
            'tenant_id' => $this->tenant->id, 'invoice_id' => $this->invoice->id, 'payment_account_id' => $this->account->id,
            'provider_purchase_id' => 'purchase-1', 'amount_cents' => 123450, 'currency' => 'MYR', 'status' => 'created',
            'checkout_url' => 'https://gate.chip-in.asia/p/purchase-1/', 'expires_at' => now()->addDay(),
        ]);

        $this->purchase = [
            'id' => 'purchase-1', 'brand_id' => 'brand-A', 'status' => 'paid',
            'payment' => ['amount' => 123450, 'currency' => 'MYR', 'paid_on' => now()->subMinutes(2)->getTimestamp()],
            'purchase' => ['currency' => 'MYR'],
            'transaction_data' => ['payment_method' => 'fpx'],
        ];
        Http::fake(['gate.chip-in.asia/api/v1/purchases/*' => fn () => Http::response($this->purchase)]);

        auth()->logout();
        TenantContext::clear();
    }

    public function test_a_valid_callback_records_one_receipt_and_posts_it(): void
    {
        $this->chipCallback()->assertOk()->assertJson(['result' => 'recorded']);

        TenantContext::setTenant($this->tenant);
        $receipt = Receipt::firstOrFail();
        $this->assertSame('chip', $receipt->source);
        $this->assertSame('fpx', $receipt->payment_method);
        $this->assertSame('purchase-1', $receipt->reference_number);
        $this->assertEquals(1234.50, (float) $receipt->amount);
        $this->assertSame($this->account->clearing_bank_account_id, $receipt->bank_account_id);
        $this->assertNull($receipt->created_by);

        $invoice = $this->invoice->fresh();
        $this->assertSame('paid', $invoice->status);
        $this->assertEquals(0, (float) $invoice->outstanding_amount);

        $request = $this->request->fresh();
        $this->assertSame('paid', $request->status);
        $this->assertSame($receipt->id, $request->receipt_id);
        $this->assertSame('fpx', $request->payment_method);

        // Dr CHIP Clearing, Cr Accounts Receivable.
        $entry = JournalEntry::where('reference_type', Receipt::class)->where('reference_id', $receipt->id)->firstOrFail();
        $lines = $entry->lines()->get()->map(fn ($l) => [$l->account->name, $l->type, (float) $l->amount])->sortBy(1)->values()->all();
        $this->assertSame([['Accounts Receivable', 'credit', 1234.5], ['CHIP Clearing', 'debit', 1234.5]], $lines);

        $delivery = DocumentDelivery::where('channel', 'chip')->firstOrFail();
        $this->assertSame('payment', $delivery->purpose);
        $this->assertSame($receipt->number, $delivery->meta['receipt_number']);

        Mail::assertQueued(OnlinePaymentReceiptMail::class, fn ($m) => $m->hasTo($this->invoice->customer->email) && $m->receipt->is($receipt));
        Notification::assertSentTo($this->owner, OnlinePaymentReceivedNotification::class);
    }

    public function test_a_replayed_callback_makes_no_second_receipt(): void
    {
        $this->chipCallback()->assertOk();
        $this->chipCallback()->assertOk()->assertJson(['result' => 'already_handled']);

        TenantContext::setTenant($this->tenant);
        $this->assertSame(1, Receipt::count());
        Mail::assertQueued(OnlinePaymentReceiptMail::class, 1);
    }

    public function test_bad_missing_or_unverifiable_signatures_write_nothing(): void
    {
        $body = $this->body();

        $this->chipCallback($body, 'garbage')->assertStatus(401);
        $this->chipCallback($body, null)->assertStatus(401);
        $this->chipCallback($body, $this->sign('{"id":"purchase-2"}'))->assertStatus(401);

        $other = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_sign($body, $raw, $other, OPENSSL_ALGO_SHA256);
        $this->chipCallback($body, base64_encode($raw))->assertStatus(401);

        // No stored key: never "skip the check".
        TenantPaymentAccount::withoutGlobalScope('tenant')->whereKey($this->account->id)->update(['public_key' => null]);
        $this->chipCallback()->assertStatus(401);

        Http::assertNothingSent();
        $this->assertSame(0, Receipt::withoutGlobalScope('tenant')->count());
        $this->assertSame('created', $this->request->fresh()->status);
    }

    public function test_amount_mismatch_is_held_for_review_and_the_owner_is_told(): void
    {
        $this->purchase['payment']['amount'] = 100000;

        $this->chipCallback()->assertOk()->assertJson(['result' => 'needs_review']);

        $this->assertHeld('amount_mismatch');
    }

    public function test_invoice_voided_or_paid_meanwhile_is_held_for_review(): void
    {
        Invoice::withoutGlobalScope('tenant')->whereKey($this->invoice->id)->update(['status' => 'void']);
        $this->chipCallback()->assertOk();
        $this->assertHeld('invoice_not_open');
    }

    public function test_invoice_paid_another_way_meanwhile_is_held_for_review(): void
    {
        Invoice::withoutGlobalScope('tenant')->whereKey($this->invoice->id)->update(['status' => 'partial', 'outstanding_amount' => 200]);
        $this->chipCallback()->assertOk();
        $this->assertHeld('invoice_paid_meanwhile');
    }

    public function test_a_payment_after_disconnecting_is_kept_for_review_not_dropped(): void
    {
        TenantContext::run($this->tenant, fn () => app(ChipConnectionService::class)->disconnect($this->account));

        $this->chipCallback()->assertOk()->assertJson(['result' => 'needs_review']);
        $this->assertHeld('request_cancelled');
    }

    public function test_a_purchase_of_another_brand_is_rejected(): void
    {
        $this->purchase['brand_id'] = 'brand-B';

        $this->chipCallback()->assertStatus(403);

        $this->assertSame(0, Receipt::withoutGlobalScope('tenant')->count());
        $this->assertSame('created', $this->request->fresh()->status);
    }

    public function test_unknown_account_unpaid_purchase_and_chip_outage(): void
    {
        $this->post('/webhooks/chip/'.\Illuminate\Support\Str::uuid(), [], [])->assertNotFound();

        $this->purchase['status'] = 'pending_execute';
        $this->chipCallback()->assertOk()->assertJson(['result' => 'not_paid']);

        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['gate.chip-in.asia/*' => Http::response([], 502)]);
        $this->chipCallback()->assertStatus(503);

        $this->assertSame(0, Receipt::withoutGlobalScope('tenant')->count());
    }

    private function assertHeld(string $reason): void
    {
        $request = $this->request->fresh();
        $this->assertSame('needs_review', $request->status);
        $this->assertSame($reason, $request->review_reason);
        $this->assertNull($request->receipt_id);
        $this->assertSame(0, Receipt::withoutGlobalScope('tenant')->count());
        Mail::assertNotQueued(OnlinePaymentReceiptMail::class);
        Notification::assertSentTo($this->owner, OnlinePaymentNeedsReviewNotification::class, fn ($n) => $n->reason === $reason);

        // Replays don't notify again.
        $this->chipCallback()->assertOk()->assertJson(['result' => 'already_handled']);
        Notification::assertSentToTimes($this->owner, OnlinePaymentNeedsReviewNotification::class, 1);
    }

    private function chipCallback(?string $body = null, string|null|false $signature = false)
    {
        $body ??= $this->body();
        $headers = ['CONTENT_TYPE' => 'application/json'];
        $signature = $signature === false ? $this->sign($body) : $signature;
        if ($signature !== null) {
            $headers['HTTP_X_SIGNATURE'] = $signature;
        }

        return $this->call('POST', route('webhooks.chip.tenant', $this->account->uuid), [], [], [], $headers, $body);
    }

    private function body(): string
    {
        // The callback body is only a pointer: the handler trusts the re-fetched purchase.
        return json_encode(['id' => 'purchase-1', 'status' => 'paid', 'payment' => ['amount' => 1]]);
    }

    private function sign(string $body): string
    {
        openssl_sign($body, $raw, $this->privateKey, OPENSSL_ALGO_SHA256);

        return base64_encode($raw);
    }

    private function postedInvoice(float $total): Invoice
    {
        $invoice = Invoice::factory()->create([
            'tenant_id' => $this->tenant->id,
            'status' => 'draft',
            'subtotal' => $total,
            'tax_amount' => 0,
            'total' => $total,
            'outstanding_amount' => $total,
        ]);
        $invoice->customer->update(['email' => 'ali@pelanggan.my']);

        $this->actingAs($this->owner)->post(route('sales.invoices.post', $invoice))->assertSessionHas('success');
        $this->assertSame('posted', $invoice->fresh()->status);
        $this->assertNotNull(ChartOfAccount::where('name', 'CHIP Clearing')->first());

        return $invoice->fresh();
    }
}
