<?php

namespace Tests\Feature\Sales;

use App\Mail\InvoiceMail;
use App\Models\Customer;
use App\Models\DemandLetter;
use App\Models\DocumentDelivery;
use App\Models\Invoice;
use App\Models\Receipt;
use App\Models\ReceiptAllocation;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Sales\DemandLetterService;
use App\Services\TenantContext;
use App\Support\Modules;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/** G3-03: Letters of Demand. */
class DemandLetterTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $user;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Modules::save(['demand_letters' => true]); // off by default (DG-10)
        $this->travelTo(Carbon::parse('2026-12-14 10:00'));

        $this->tenant = Tenant::factory()->create(['name' => 'Kedai Contoh Sdn Bhd', 'email' => 'akaun@kedaicontoh.my']);
        $this->user = $this->memberOf($this->tenant);
        TenantContext::setTenant($this->tenant);
        $this->actingAs($this->user);
    }

    public function test_pre_checks_refuse_and_warn(): void
    {
        $service = app(DemandLetterService::class);

        $nothingOwed = $this->customer('Tiada Hutang');
        $this->assertSame(['no_balance'], $service->check($nothingOwed)['refusals']);

        $recent = $this->customer('Baru Lewat');
        $this->invoice($recent, 500, '2026-11-20', '2026-11-30'); // 14 days overdue
        $this->assertSame(['not_overdue_enough'], $service->check($recent)['refusals']);

        $disputed = $this->customer('Bertikai');
        $this->invoice($disputed, 500, '2026-09-01', '2026-09-30');
        $disputed->update(['in_dispute' => true]);
        $this->assertContains('dispute', $service->check($disputed)['refusals']);

        $ok = $this->customer('Ali Trading');
        $old = $this->invoice($ok, 800, '2026-09-01', '2026-09-30'); // 75 days overdue
        $new = $this->invoice($ok, 200, '2026-12-01', '2026-12-31'); // not due
        $check = $service->check($ok);
        $this->assertSame([], $check['refusals']);
        $this->assertSame([], $check['warnings']);
        $this->assertSame(1000.0, $check['balance']);
        $byId = collect($check['invoices'])->keyBy('id');
        $this->assertTrue($byId[$old->id]['suggested']);
        $this->assertFalse($byId[$new->id]['eligible']);

        $this->issue($ok, [$old->id]);
        $this->assertEqualsCanonicalizing(['recent_contact', 'open_letter'], $service->check($ok)['warnings']);
    }

    public function test_issue_numbers_freezes_and_stores_the_pdf(): void
    {
        $c = $this->customer();
        $a = $this->invoice($c, 800, '2026-09-01', '2026-09-30');
        $b = $this->invoice($c, 150.5, '2026-10-01', '2026-10-31');

        $this->post(route('sales.demand-letters.store', $c), $this->payload([$a->id, $b->id]))
            ->assertRedirect()->assertSessionHas('success');

        $letter = DemandLetter::firstOrFail();
        $this->assertSame('LOD-2026-0001', $letter->number);
        $this->assertSame('950.50', (string) $letter->amount);
        $this->assertSame('2026-12-28', $letter->deadline_on->toDateString());
        $this->assertSame([$a->id, $b->id], $letter->invoiceIds());
        $this->assertSame($this->user->id, $letter->issued_by);
        $this->assertNull($letter->details['interest']);
        Storage::disk('local')->assertExists($letter->pdf_path);
        $stored = Storage::disk('local')->get($letter->pdf_path);
        $this->assertStringStartsWith('%PDF', $stored);

        // Second letter: next number. The first letter's PDF never changes, even after a payment.
        $this->receipt($c, 100, '2026-12-14', [$b->id => 100]);
        $this->issue($c, [$a->id]);
        $this->assertSame('LOD-2026-0002', DemandLetter::latest('id')->value('number'));
        $this->assertSame($stored, Storage::disk('local')->get($letter->fresh()->pdf_path));
        $this->get(route('sales.demand-letters.pdf', $letter))->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_letter_wording_in_malay_and_english_and_interest_only_when_given(): void
    {
        $c = $this->customer();
        $inv = $this->invoice($c, 1234.5, '2026-09-01', '2026-09-30');
        $service = app(DemandLetterService::class);

        $ms = $this->issue($c, [$inv->id]);
        $html = $service->html($ms);
        $this->assertStringContainsString('TUNTUTAN BAYARAN HUTANG SEBANYAK RM 1,234.50', $html);
        $this->assertStringContainsString('Pos Berdaftar / E-mel', $html);
        $this->assertStringContainsString($ms->number, $html);
        $this->assertStringContainsString('prosiding undang-undang', $html);
        $this->assertStringNotContainsString('Faedah', $html);
        $this->assertStringNotContainsStringIgnoringCase('without prejudice', $html);
        $this->assertStringNotContainsStringIgnoringCase('tanpa prejudis', $html);
        $this->assertStringNotContainsStringIgnoringCase('small claims', $html);

        $en = $this->issue($c, [$inv->id], ['locale' => 'en', 'interest_rate' => '8', 'interest_basis' => 'clause 7 of our Terms of Sale']);
        $html = $service->html($en);
        $this->assertStringContainsString('DEMAND FOR PAYMENT OF DEBT OF RM 1,234.50', $html);
        $this->assertStringContainsString('Interest at 8% per annum', $html);
        $this->assertStringContainsString('clause 7 of our Terms of Sale', $html);
        $this->assertSame(config('app.locale'), app()->getLocale(), 'rendering must not change the app locale');
    }

    public function test_issue_is_refused_server_side_and_needs_sales_approve(): void
    {
        $c = $this->customer();
        $fresh = $this->invoice($c, 500, '2026-12-01', '2026-12-31');

        $this->post(route('sales.demand-letters.store', $c), $this->payload([$fresh->id]))->assertSessionHasErrors('customer');

        $old = $this->invoice($c, 500, '2026-09-01', '2026-09-30');
        // A not-yet-due invoice can't be slipped in.
        $this->post(route('sales.demand-letters.store', $c), $this->payload([$old->id, $fresh->id]))->assertSessionHasErrors('invoice_ids');
        // Interest needs both rate and basis.
        $this->post(route('sales.demand-letters.store', $c), $this->payload([$old->id], ['interest_rate' => '8']))->assertSessionHasErrors('interest_basis');
        $this->assertSame(0, DemandLetter::count());

        $clerk = User::factory()->create(['current_tenant_id' => $this->tenant->id]);
        $clerk->tenants()->attach($this->tenant->id, ['is_active' => true]);
        $this->actingAs($clerk);
        $this->post(route('sales.demand-letters.store', $c), $this->payload([$old->id]))->assertForbidden();
    }

    public function test_settled_automatically_when_its_invoices_are_paid(): void
    {
        $c = $this->customer();
        $a = $this->invoice($c, 300, '2026-09-01', '2026-09-30');
        $b = $this->invoice($c, 200, '2026-09-05', '2026-10-05');
        $letter = $this->issue($c, [$a->id, $b->id]);

        $this->receipt($c, 300, '2026-12-14', [$a->id => 300]);
        $a->recalculateBalance();
        $this->assertSame('issued', $letter->fresh()->status);

        $this->receipt($c, 200, '2026-12-14', [$b->id => 200]);
        $b->recalculateBalance();
        $letter->refresh();
        $this->assertSame('settled', $letter->status);
        $this->assertNotNull($letter->settled_at);
    }

    public function test_email_link_and_print_are_logged_and_the_link_shows_the_letter(): void
    {
        $c = $this->customer();
        $letter = $this->issue($c, [$this->invoice($c, 800, '2026-09-01', '2026-09-30')->id]);

        $this->post(route('sales.demand-letters.send.email', $letter), [
            'to' => 'ali@pelanggan.my', 'subject' => 'Surat Tuntutan', 'body' => 'Sila jelaskan.',
        ])->assertSessionHas('success');

        $email = DocumentDelivery::where('channel', 'email')->firstOrFail();
        $this->assertSame('demand', $email->purpose);
        $this->assertSame('sent', $email->status);
        /** @var Email $message */
        $message = Mail::mailer()->getSymfonyTransport()->messages()->first()->getOriginalMessage();
        $this->assertSame((string) $email->id, $message->getHeaders()->get(InvoiceMail::DELIVERY_HEADER)->getBodyAsString());
        $this->assertSame(Storage::disk('local')->get($letter->pdf_path), $message->getAttachments()[0]->getBody());

        $this->postJson(route('sales.demand-letters.printed', $letter))->assertOk()->assertJsonPath('pdf_url', route('sales.demand-letters.pdf', $letter));
        $this->assertSame(1, DocumentDelivery::where('channel', 'print')->count());

        $url = $this->postJson(route('sales.demand-letters.link', $letter))->assertOk()->json('url');

        $this->asGuest();
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Public/SharedDemandLetter')
            ->where('letter.number', $letter->number)
            ->where('letter.amount', 800)
            ->missing('letter.invoices.0.id'));
        $this->get($url.'/pdf')->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_withdrawing_kills_links_and_resumes_reminders(): void
    {
        Mail::fake();
        $this->tenant->update(['settings' => ['reminders' => ['payment_reminders' => true]]]);
        $c = $this->customer();
        $inv = $this->invoice($c, 800, '2026-10-15', '2026-11-14'); // 30 days overdue: a reminder milestone
        $letter = $this->issue($c, [$inv->id]);
        $url = $this->postJson(route('sales.demand-letters.link', $letter))->json('url');

        // Reminders pause while the letter is open. (G2-02 sends reminders as InvoiceMail.)
        $this->artisan('invoices:payment-reminders')->assertSuccessful();
        Mail::assertNotQueued(\App\Mail\InvoiceMail::class);
        Mail::assertNotSent(\App\Mail\InvoiceMail::class);

        TenantContext::setTenant($this->tenant);
        $this->post(route('sales.demand-letters.withdraw', $letter), ['reason' => 'Pelanggan membayar secara ansuran'])->assertSessionHas('success');
        $this->assertSame('withdrawn', $letter->fresh()->status);
        $this->post(route('sales.demand-letters.send.email', $letter), ['to' => 'a@b.my', 'subject' => 's', 'body' => 'b'])->assertStatus(422);

        $this->artisan('invoices:payment-reminders')->assertSuccessful();
        Mail::assertQueued(\App\Mail\InvoiceMail::class, fn ($m) => $m->hasTo($c->email));

        $this->asGuest();
        $this->get($url)->assertNotFound();
    }

    public function test_dispute_flag_and_open_letter_show_on_statement_and_aging(): void
    {
        $c = $this->customer();
        $letter = $this->issue($c, [$this->invoice($c, 800, '2026-09-01', '2026-09-30')->id]);

        $this->get(route('sales.customers.statement', $c))->assertInertia(fn (Assert $page) => $page
            ->where('demandLetter.number', $letter->number)
            ->where('demandLetter.deadline_on', '2026-12-28'));
        $this->get(route('reports.ar-aging'))->assertInertia(fn (Assert $page) => $page
            ->where("demandLetters.{$c->id}.number", $letter->number));

        $this->post(route('sales.customers.dispute', $c), ['in_dispute' => true, 'note' => 'Barang rosak'])->assertSessionHas('success');
        $this->assertTrue($c->fresh()->in_dispute);
        $this->get(route('sales.demand-letters.create', $c))->assertInertia(fn (Assert $page) => $page
            ->component('Sales/DemandLetters/Create')
            ->where('check.refusals', ['dispute']));
    }

    public function test_module_switch_and_tenant_isolation(): void
    {
        $c = $this->customer();
        $letter = $this->issue($c, [$this->invoice($c, 800, '2026-09-01', '2026-09-30')->id]);

        $other = Tenant::factory()->create();
        TenantContext::setTenant($other);
        $this->actingAs($this->memberOf($other));
        $this->get(route('sales.demand-letters.show', $letter))->assertNotFound();
        $this->get(route('sales.demand-letters.pdf', $letter))->assertNotFound();

        TenantContext::setTenant($this->tenant);
        $this->actingAs($this->user);
        Modules::save(['demand_letters' => false]);
        $this->postJson(route('sales.demand-letters.link', $letter))->assertForbidden();
        $this->get(route('sales.customers.statement', $c))->assertInertia(fn (Assert $page) => $page->where('demandLettersEnabled', false));
    }

    public function test_off_by_default_until_the_super_admin_turns_it_on(): void
    {
        $c = $this->customer();
        $this->invoice($c, 800, '2026-09-01', '2026-09-30');
        \App\Models\SystemSetting::where('group', Modules::GROUP)->where('key', 'demand_letters')->delete();
        \Illuminate\Support\Facades\Cache::flush();

        $this->assertFalse(Modules::enabled('demand_letters'));
        $this->get(route('sales.demand-letters.create', $c))->assertRedirect(route('dashboard'));
        $this->post(route('sales.demand-letters.store', $c), $this->payload([1]))->assertForbidden();
        $this->get(route('sales.customers.statement', $c))->assertInertia(fn (Assert $page) => $page->where('demandLettersEnabled', false));
        $this->assertSame(0, DemandLetter::count());

        Modules::save(['demand_letters' => true]);
        $this->get(route('sales.demand-letters.create', $c))->assertOk();
    }

    // ---- helpers -----------------------------------------------------------------------------------

    private function payload(array $invoiceIds, array $extra = []): array
    {
        return $extra + [
            'invoice_ids' => $invoiceIds,
            'deadline_days' => 14,
            'locale' => 'ms',
            'signatory_name' => 'Siti Aminah',
            'signatory_title' => 'Pengarah',
        ];
    }

    private function issue(Customer $c, array $invoiceIds, array $extra = []): DemandLetter
    {
        return app(DemandLetterService::class)->issue($c, $this->payload($invoiceIds, $extra));
    }

    private function customer(string $name = 'Ali Trading'): Customer
    {
        return Customer::factory()->create(['tenant_id' => $this->tenant->id, 'name' => $name, 'company_name' => null, 'email' => 'ali@pelanggan.my']);
    }

    private function invoice(Customer $c, float $total, string $date, string $due): Invoice
    {
        return Invoice::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $c->id,
            'number' => 'INV-'.(++$this->seq),
            'status' => 'posted',
            'date' => $date,
            'due_date' => $due,
            'subtotal' => $total,
            'total' => $total,
            'outstanding_amount' => $total,
        ]);
    }

    /** @param  array<int, float|int>  $allocations */
    private function receipt(Customer $c, float $amount, string $date, array $allocations): Receipt
    {
        $receipt = Receipt::create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $c->id,
            'number' => 'RC-'.(++$this->seq),
            'date' => $date,
            'amount' => $amount,
            'payment_method' => 'bank_transfer',
            'status' => 'posted',
        ]);
        foreach ($allocations as $invoiceId => $value) {
            ReceiptAllocation::create(['receipt_id' => $receipt->id, 'invoice_id' => $invoiceId, 'amount' => $value]);
        }

        return $receipt;
    }

    private function memberOf(Tenant $tenant): User
    {
        $user = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $tenant->id]);
        $user->tenants()->attach($tenant->id, ['is_active' => true]);

        return $user;
    }

    private function asGuest(): void
    {
        auth()->logout();
        TenantContext::clear();
    }
}
