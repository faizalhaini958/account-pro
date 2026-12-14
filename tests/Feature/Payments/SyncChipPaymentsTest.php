<?php

namespace Tests\Feature\Payments;

use App\Models\Invoice;
use App\Models\PaymentRequest;
use App\Models\Receipt;
use App\Models\Tenant;
use App\Models\TenantPaymentAccount;
use App\Models\User;
use App\Services\Payments\ChipConnectionService;
use App\Services\TenantContext;
use App\Support\OnlinePaymentsHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\AssertsBooksBalance;
use Tests\Concerns\CreatesTenantMembers;
use Tests\TestCase;

/** G4-05: the missed-webhook sweeper and purchase expiry. */
class SyncChipPaymentsTest extends TestCase
{
    use AssertsBooksBalance;
    use CreatesTenantMembers;
    use RefreshDatabase;

    private \OpenSSLAsymmetricKey $privateKey;

    private Tenant $tenant;

    private User $owner;

    private TenantPaymentAccount $account;

    /** purchase id => CHIP status */
    private array $chip = [];

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Notification::fake();
        $this->seedRoles();
        $this->travelTo(now()->setDate(2026, 12, 14)->setTime(10, 0));

        $this->privateKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->tenant = Tenant::factory()->create(['email' => 'akaun@kedaicontoh.my']);
        $this->owner = $this->memberWithRole($this->tenant, 'owner');
        $this->subscribe($this->owner);
        TenantContext::setTenant($this->tenant);

        $this->account = TenantPaymentAccount::create([
            'tenant_id' => $this->tenant->id, 'provider' => 'chip', 'brand_id' => 'brand-A',
            'api_key' => 'test-chip-key-not-real-0123456789abcdef', 'api_key_last4' => 'cdef',
            'public_key' => openssl_pkey_get_details($this->privateKey)['key'], 'status' => 'active',
            'clearing_bank_account_id' => app(ChipConnectionService::class)->ensureClearingAccount($this->tenant)->id,
        ]);

        Http::fake(['gate.chip-in.asia/api/v1/purchases/*' => function (Request $r) {
            $id = basename(rtrim(parse_url($r->url(), PHP_URL_PATH), '/'));
            if (($this->chip[$id] ?? null) === 'down') {
                return Http::response([], 502);
            }

            return Http::response([
                'id' => $id, 'brand_id' => 'brand-A', 'status' => $this->chip[$id] ?? 'created',
                'payment' => ['amount' => 50000, 'currency' => 'MYR', 'paid_on' => now()->subMinutes(30)->getTimestamp()],
                'transaction_data' => ['payment_method' => 'duitnow_qr'],
            ]);
        }]);
    }

    public function test_a_missed_webhook_is_recorded_and_a_late_webhook_adds_nothing(): void
    {
        $request = $this->request(createdMinutesAgo: 20);
        $this->chip[$request->provider_purchase_id] = 'paid';

        $this->artisan('payments:sync-chip')->assertSuccessful();

        $request->refresh();
        $this->assertSame('paid', $request->status);
        $this->assertSame('duitnow_qr', $request->payment_method);
        $this->assertSame(1, Receipt::count());
        $this->assertSame('paid', $request->invoice->fresh()->status);

        // CHIP's callback finally arrives: still one receipt.
        $body = json_encode(['id' => $request->provider_purchase_id]);
        openssl_sign($body, $raw, $this->privateKey, OPENSSL_ALGO_SHA256);
        $this->call('POST', route('webhooks.chip.tenant', $this->account->uuid), [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_SIGNATURE' => base64_encode($raw),
        ], $body)->assertOk()->assertJson(['result' => 'already_handled']);

        TenantContext::setTenant($this->tenant);
        $this->assertSame(1, Receipt::count());

        // And the sweeper leaves a paid request alone.
        $this->artisan('payments:sync-chip')->assertSuccessful();
        $this->assertSame(1, Receipt::count());
    }

    public function test_statuses_and_expiry(): void
    {
        $young = $this->request(createdMinutesAgo: 5);
        $expiredAtChip = $this->request(createdMinutesAgo: 60);
        $cancelled = $this->request(createdMinutesAgo: 60);
        $errored = $this->request(createdMinutesAgo: 60);
        $stillOpen = $this->request(createdMinutesAgo: 60);
        $pastOurExpiry = $this->request(createdMinutesAgo: 25 * 60);
        $ancient = $this->request(createdMinutesAgo: 5 * 24 * 60);
        $chipDown = $this->request(createdMinutesAgo: 60);

        $this->chip[$young->provider_purchase_id] = 'paid';
        $this->chip[$expiredAtChip->provider_purchase_id] = 'expired';
        $this->chip[$cancelled->provider_purchase_id] = 'cancelled';
        $this->chip[$errored->provider_purchase_id] = 'error';
        $this->chip[$chipDown->provider_purchase_id] = 'down';

        $this->artisan('payments:sync-chip')->assertSuccessful();

        $this->assertSame('created', $young->fresh()->status, 'too young: left for the webhook');
        $this->assertSame('expired', $expiredAtChip->fresh()->status);
        $this->assertSame('cancelled', $cancelled->fresh()->status);
        $this->assertSame('failed', $errored->fresh()->status);
        $this->assertSame('created', $stillOpen->fresh()->status);
        $this->assertSame('expired', $pastOurExpiry->fresh()->status);
        $this->assertSame('expired', $ancient->fresh()->status);
        $this->assertSame('created', $chipDown->fresh()->status, 'CHIP outage: try again next run');

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), $young->provider_purchase_id));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), $ancient->provider_purchase_id));
        $this->assertSame(0, Receipt::count());
    }

    public function test_a_disconnected_account_is_still_checked_and_held_for_review(): void
    {
        $request = $this->request(createdMinutesAgo: 20);
        $this->chip[$request->provider_purchase_id] = 'paid';
        app(ChipConnectionService::class)->disconnect($this->account); // cancels the open request

        // The cancelled request isn't swept; a request the disconnect missed would be.
        PaymentRequest::whereKey($request->id)->update(['status' => 'created']);
        TenantPaymentAccount::whereKey($this->account->id)->update(['status' => 'disabled']);

        $this->artisan('payments:sync-chip')->assertSuccessful();

        $this->assertSame('paid', $request->fresh()->status, 'the request itself was open, so it is recorded');
        $this->assertSame(1, Receipt::count());
    }

    public function test_dry_run_changes_nothing(): void
    {
        $paid = $this->request(createdMinutesAgo: 20);
        $this->chip[$paid->provider_purchase_id] = 'paid';
        $old = $this->request(createdMinutesAgo: 5 * 24 * 60);

        $this->artisan('payments:sync-chip', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame('created', $paid->fresh()->status);
        $this->assertSame('created', $old->fresh()->status);
        $this->assertSame(0, Receipt::count());
        $this->assertNull(OnlinePaymentsHealth::summary()['last_sweep_at']);
    }

    public function test_admin_dashboard_shows_review_count_and_last_callback(): void
    {
        config(['features.online_payments' => true]);
        $this->request(createdMinutesAgo: 60)->update(['status' => 'needs_review', 'review_reason' => 'amount_mismatch']);
        $this->artisan('payments:sync-chip')->assertSuccessful();
        OnlinePaymentsHealth::webhookReceived();

        $admin = User::factory()->create(['is_super_admin' => true]);
        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('onlinePayments.enabled', true)
                ->where('onlinePayments.needs_review', 1)
                ->where('onlinePayments.connected_accounts', 1)
                ->where('onlinePayments.last_webhook_at', fn ($v) => $v !== null)
                ->where('onlinePayments.last_sweep_at', fn ($v) => $v !== null));
    }

    private function request(int $createdMinutesAgo): PaymentRequest
    {
        TenantContext::setTenant($this->tenant);
        $created = now()->subMinutes($createdMinutesAgo);
        $invoice = Invoice::factory()->create([
            'tenant_id' => $this->tenant->id, 'status' => 'posted', 'subtotal' => 500, 'tax_amount' => 0,
            'total' => 500, 'outstanding_amount' => 500,
        ]);

        $request = PaymentRequest::create([
            'tenant_id' => $this->tenant->id, 'invoice_id' => $invoice->id, 'payment_account_id' => $this->account->id,
            'provider_purchase_id' => 'purchase-'.(++$this->seq), 'amount_cents' => 50000, 'currency' => 'MYR',
            'status' => 'created', 'checkout_url' => 'https://gate.chip-in.asia/p/x/', 'expires_at' => $created->copy()->addDay(),
        ]);
        $request->forceFill(['created_at' => $created])->saveQuietly();

        return $request->fresh();
    }
}
