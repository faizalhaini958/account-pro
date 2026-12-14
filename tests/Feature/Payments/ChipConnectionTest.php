<?php

namespace Tests\Feature\Payments;

use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\Tenant;
use App\Models\TenantPaymentAccount;
use App\Models\User;
use App\Services\Payments\ChipConnectionService;
use App\Services\TenantContext;
use App\Support\Modules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenantMembers;
use Tests\TestCase;

/** G4-01: a company connects its own CHIP account (DG-1). */
class ChipConnectionTest extends TestCase
{
    use CreatesTenantMembers;
    use RefreshDatabase;

    private const KEY = 'test-chip-key-not-real-0123456789abcdefwxyz';

    private const PEM = "-----BEGIN PUBLIC KEY-----\nMIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAtest\n-----END PUBLIC KEY-----";

    private Tenant $tenant;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.online_payments' => true]);
        $this->seedRoles();
        $this->tenant = Tenant::factory()->create(['name' => 'Kedai Contoh Sdn Bhd']);
        $this->owner = $this->memberWithRole($this->tenant, 'owner');
        $this->subscribe($this->owner);
        TenantContext::setTenant($this->tenant);
    }

    public function test_owner_connects_after_a_passing_test_and_the_key_is_encrypted(): void
    {
        $this->fakeChip();

        $this->actingAs($this->owner)
            ->post(route('master.settings.online-payments.store'), ['brand_id' => 'brand-123', 'api_key' => self::KEY, 'is_sandbox' => true])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $account = TenantPaymentAccount::firstOrFail();
        $this->assertSame('active', $account->status);
        $this->assertSame('brand-123', $account->brand_id);
        $this->assertSame('wxyz', $account->api_key_last4);
        $this->assertSame(self::KEY, $account->api_key);
        $this->assertTrue($account->is_sandbox);
        $this->assertSame(['fpx', 'duitnow_qr', 'visa', 'mastercard'], $account->payment_methods);
        $this->assertStringContainsString('BEGIN PUBLIC KEY', $account->public_key);
        $this->assertNotNull($account->uuid);

        // Encrypted at rest.
        $raw = DB::table('tenant_payment_accounts')->value('api_key');
        $this->assertStringNotContainsString(self::KEY, $raw);
        $this->assertArrayNotHasKey('api_key', $account->toArray());

        // Called CHIP with the key and the brand.
        Http::assertSent(fn (Request $r) => str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/public_key/')
            && $r->hasHeader('Authorization', 'Bearer '.self::KEY));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/payment_methods/') && str_contains($r->url(), 'brand_id=brand-123'));
    }

    public function test_a_chip_clearing_account_is_created_once_with_its_gl_account(): void
    {
        $this->fakeChip();
        // Code 1150 is already used by the company for something else.
        ChartOfAccount::create(['tenant_id' => $this->tenant->id, 'code' => '1150', 'name' => 'Deposits', 'type' => 'asset', 'subtype' => 'current_asset']);

        $this->connect();

        $clearing = TenantPaymentAccount::firstOrFail()->clearingBankAccount;
        $this->assertSame('CHIP Clearing', $clearing->name);
        $this->assertSame(ChipConnectionService::CLEARING_ACCOUNT_TYPE, $clearing->account_type);
        $this->assertFalse($clearing->show_on_documents);
        $this->assertSame('1151', $clearing->chartOfAccount->code);
        $this->assertSame('asset', $clearing->chartOfAccount->type);

        $this->connect(['api_key' => '']); // update, keep key
        $this->assertSame(1, BankAccount::where('account_type', ChipConnectionService::CLEARING_ACCOUNT_TYPE)->count());
        $this->assertSame(self::KEY, TenantPaymentAccount::firstOrFail()->api_key);
    }

    public function test_an_existing_bank_account_can_be_the_clearing_account(): void
    {
        $this->fakeChip();
        $bank = BankAccount::factory()->create(['tenant_id' => $this->tenant->id, 'account_id' => ChartOfAccount::where('code', '1102')->value('id')]);

        $this->connect(['clearing_bank_account_id' => $bank->id]);

        $this->assertSame($bank->id, TenantPaymentAccount::firstOrFail()->clearing_bank_account_id);
        $this->assertSame(0, BankAccount::where('account_type', ChipConnectionService::CLEARING_ACCOUNT_TYPE)->count());
    }

    public function test_a_rejected_key_saves_nothing_and_never_replaces_a_working_connection(): void
    {
        Http::fake(['gate.chip-in.asia/*' => Http::response(['__all__' => [['message' => 'Invalid token']]], 401)]);

        $this->actingAs($this->owner)
            ->post(route('master.settings.online-payments.store'), ['brand_id' => 'brand-123', 'api_key' => self::KEY])
            ->assertSessionHasErrors(['api_key' => 'CHIP rejected the API key. Check you copied the secret key for this Brand ID.']);
        $this->assertSame(0, TenantPaymentAccount::count());
        $this->assertSame(0, BankAccount::where('account_type', ChipConnectionService::CLEARING_ACCOUNT_TYPE)->count());

        // A working connection survives a bad replacement key.
        Http::swap(new \Illuminate\Http\Client\Factory);
        $this->fakeChip();
        $this->connect();
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['gate.chip-in.asia/*' => Http::response([], 401)]);
        $this->connect(['api_key' => 'test-chip-key-wrong-0123456789abcdef']);

        $account = TenantPaymentAccount::firstOrFail();
        $this->assertSame(self::KEY, $account->api_key);
        $this->assertSame('active', $account->status);
    }

    public function test_the_key_never_reaches_the_browser(): void
    {
        $this->fakeChip();
        $this->connect();

        $response = $this->actingAs($this->owner)->get(route('master.settings.online-payments'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Settings/OnlinePayments')
                ->where('connection.api_key_last4', 'wxyz')
                ->where('connection.status', 'active')
                ->missing('connection.api_key')
                ->missing('connection.public_key'));

        $this->assertStringNotContainsString(self::KEY, $response->getContent());
        $this->assertStringNotContainsString('BEGIN PUBLIC KEY', $response->getContent());
    }

    public function test_test_disconnect_and_reconnect(): void
    {
        $this->fakeChip();
        $this->connect();
        $account = TenantPaymentAccount::firstOrFail();

        // CHIP starts rejecting the key: the connection is marked not working.
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['gate.chip-in.asia/*' => Http::response([], 403)]);
        $this->actingAs($this->owner)->post(route('master.settings.online-payments.test'))->assertSessionHas('error');
        $account->refresh();
        $this->assertSame('error', $account->status);
        $this->assertNotNull($account->last_error);
        $this->assertNull(TenantPaymentAccount::activeChipFor($this->tenant->id));

        Http::swap(new \Illuminate\Http\Client\Factory);
        $this->fakeChip();
        $this->actingAs($this->owner)->post(route('master.settings.online-payments.test'))->assertSessionHas('success');
        $this->assertSame('active', $account->fresh()->status);

        $this->actingAs($this->owner)->delete(route('master.settings.online-payments.destroy'))->assertSessionHas('success');
        $this->assertSame('disabled', $account->fresh()->status);
        $this->assertNull(TenantPaymentAccount::activeChipFor($this->tenant->id));

        // A plain test keeps it disconnected; "Test and reconnect" is the same button on a disabled one.
        $this->actingAs($this->owner)->post(route('master.settings.online-payments.test'))->assertSessionHas('success');
        $this->assertSame('active', $account->fresh()->status);
    }

    public function test_only_the_owner_and_only_with_the_feature_on(): void
    {
        $this->fakeChip();
        $admin = $this->memberWithRole($this->tenant, 'admin');
        $this->subscribe($admin);

        $this->actingAs($admin)->get(route('master.settings.online-payments'))->assertForbidden();
        $this->actingAs($admin)->post(route('master.settings.online-payments.store'), ['brand_id' => 'b', 'api_key' => self::KEY])->assertForbidden();
        $this->assertSame(0, TenantPaymentAccount::count());

        config(['features.online_payments' => false]);
        $this->actingAs($this->owner)->get(route('master.settings.online-payments'))->assertNotFound();

        config(['features.online_payments' => true]);
        Modules::save(['online_payments' => false]);
        $this->actingAs($this->owner)->get(route('master.settings.online-payments'))->assertRedirect(route('dashboard'));
    }

    public function test_another_company_never_sees_this_connection(): void
    {
        $this->fakeChip();
        $this->connect();

        $other = Tenant::factory()->create();
        $otherOwner = $this->memberWithRole($other, 'owner');
        $this->subscribe($otherOwner);
        TenantContext::setTenant($other);

        $this->actingAs($otherOwner)->get(route('master.settings.online-payments'))
            ->assertInertia(fn (Assert $page) => $page->where('connection', null));
        $this->assertNull(TenantPaymentAccount::activeChipFor($other->id));
        $this->assertNotNull(TenantPaymentAccount::activeChipFor($this->tenant->id));
    }

    private function connect(array $overrides = []): void
    {
        $this->actingAs($this->owner)->post(route('master.settings.online-payments.store'), $overrides + [
            'brand_id' => 'brand-123',
            'api_key' => self::KEY,
            'is_sandbox' => true,
        ]);
    }

    private function fakeChip(): void
    {
        Http::fake([
            'gate.chip-in.asia/api/v1/public_key/*' => Http::response(json_encode(self::PEM), 200, ['Content-Type' => 'application/json']),
            'gate.chip-in.asia/api/v1/payment_methods/*' => Http::response([
                'available_payment_methods' => ['fpx', 'duitnow_qr', 'visa', 'mastercard'],
                'names' => ['fpx' => 'FPX'],
            ]),
        ]);
    }
}
