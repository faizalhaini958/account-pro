<?php

namespace Tests\Feature\Sales;

use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Receipt;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PostingService;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** P1-07 + decision D4: receipts are voided, never deleted. */
class ReceiptVoidTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\AssertsBooksBalance;

    private Tenant $tenant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->tenant = Tenant::factory()->create();
        TenantContext::setTenant($this->tenant);
        $this->user = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $this->tenant->id]);
        $this->user->tenants()->attach($this->tenant->id, ['is_active' => true]);
        $this->actingAs($this->user);
    }

    public function test_voiding_keeps_the_receipt_reverses_gl_and_restores_the_invoice(): void
    {
        [$invoice, $receipt] = $this->receiptFor(60);
        $this->assertSame('partial', $invoice->fresh()->status);

        $this->post(route('sales.receipts.void', $receipt), ['reason' => 'Cek tak laku'])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $receipt->refresh();
        $this->assertNotSoftDeleted($receipt);
        $this->assertTrue($receipt->isVoid());
        $this->assertSame('Cek tak laku', $receipt->void_reason);
        $this->assertSame($this->user->id, $receipt->voided_by);
        $this->assertNotNull($receipt->voided_at);
        $this->assertCount(1, $receipt->allocations, 'allocations stay for the audit trail');
        Storage::disk('local')->assertExists($receipt->evidence_path);

        $invoice->refresh();
        $this->assertSame('posted', $invoice->status);
        $this->assertEquals(0, $invoice->paid_amount);
        $this->assertEquals(100, $invoice->outstanding_amount);

        $entries = JournalEntry::where('reference_type', Receipt::class)->where('reference_id', $receipt->id)->get();
        $this->assertCount(2, $entries, 'original + reversal');
        $original = $entries->firstWhere('reference_number', $receipt->number);
        $reversal = $entries->firstWhere('reference_number', 'REV-'.$original->number);
        $this->assertNotNull($reversal);
        $this->assertSame('posted', $original->fresh()->status, 'original stays posted; the reversal cancels it');
        foreach ($original->lines as $line) {
            $mirror = $reversal->lines->firstWhere('account_id', $line->account_id);
            $this->assertEquals($line->amount, $mirror->amount);
            $this->assertNotSame($line->type, $mirror->type);
        }
    }

    public function test_full_payment_void_returns_the_invoice_to_posted(): void
    {
        [$invoice, $receipt] = $this->receiptFor(100);
        $this->assertSame('paid', $invoice->fresh()->status);

        $this->post(route('sales.receipts.void', $receipt), ['reason' => 'Salah pelanggan'])->assertRedirect();

        $this->assertSame('posted', $invoice->fresh()->status);
        $this->assertEquals(100, $invoice->fresh()->outstanding_amount);
    }

    public function test_a_receipt_cannot_be_voided_twice(): void
    {
        [, $receipt] = $this->receiptFor(60);

        $this->post(route('sales.receipts.void', $receipt), ['reason' => 'x'])->assertSessionHasNoErrors();
        $this->post(route('sales.receipts.void', $receipt), ['reason' => 'x'])->assertSessionHasErrors('reason');

        $this->assertSame(1, JournalEntry::where('reference_type', Receipt::class)->where('reference_number', 'like', 'REV-%')->count());
    }

    public function test_a_reason_is_required(): void
    {
        [, $receipt] = $this->receiptFor(60);

        $this->post(route('sales.receipts.void', $receipt), [])->assertSessionHasErrors('reason');

        $this->assertFalse($receipt->fresh()->isVoid());
    }

    public function test_receipts_cannot_be_deleted(): void
    {
        [, $receipt] = $this->receiptFor(60);

        $this->assertFalse(Route::has('sales.receipts.destroy'));
        $this->delete('/sales/receipts/'.$receipt->id)->assertStatus(405);
        $this->assertNotSoftDeleted($receipt);
    }

    public function test_on_failure_nothing_changes(): void
    {
        [$invoice, $receipt] = $this->receiptFor(60);

        $this->partialMock(PostingService::class, function ($mock) {
            $mock->shouldReceive('reverse')->andThrow(new \RuntimeException('GL is down'));
        });

        $this->post(route('sales.receipts.void', $receipt), ['reason' => 'x'])->assertServerError();

        $this->assertFalse($receipt->fresh()->isVoid());
        $this->assertSame('partial', $invoice->fresh()->status);
        $this->assertEquals(40, $invoice->fresh()->outstanding_amount);
    }

    public function test_void_status_shows_on_the_show_page_and_pdf(): void
    {
        [, $receipt] = $this->receiptFor(60);
        $this->post(route('sales.receipts.void', $receipt), ['reason' => 'Cek tak laku']);

        $this->get(route('sales.receipts.show', $receipt))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('receipt.status', 'void')
                ->where('receipt.void_reason', 'Cek tak laku')
                ->where('receipt.voided_by_user.id', $this->user->id)
                ->etc());

        $this->get(route('sales.receipts.pdf', $receipt))->assertOk();
    }

    /** @return array{Invoice, Receipt} */
    private function receiptFor(float $amount): array
    {
        $invoice = Invoice::factory()->create([
            'tenant_id' => $this->tenant->id, 'status' => 'posted',
            'total' => 100, 'outstanding_amount' => 100, 'paid_amount' => 0,
        ]);
        $bank = BankAccount::factory()->create([
            'tenant_id' => $this->tenant->id,
            'account_id' => ChartOfAccount::where('code', '1102')->value('id'),
        ]);

        $this->post(route('sales.receipts.store'), [
            'customer_id' => $invoice->customer_id,
            'bank_account_id' => $bank->id,
            'date' => '2026-12-11',
            'payment_method' => 'Cash',
            'amount' => $amount,
            'evidence' => UploadedFile::fake()->create('slip.pdf', 10, 'application/pdf'),
            'allocations' => [['invoice_id' => $invoice->id, 'amount' => $amount]],
        ])->assertSessionHasNoErrors();

        return [$invoice, Receipt::latest('id')->firstOrFail()];
    }
}
