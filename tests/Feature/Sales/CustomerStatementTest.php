<?php

namespace Tests\Feature\Sales;

use App\Mail\CustomerStatementMail;
use App\Mail\InvoiceMail;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\CustomerStatement;
use App\Models\DocumentDelivery;
use App\Models\DocumentShare;
use App\Models\Invoice;
use App\Models\Receipt;
use App\Models\ReceiptAllocation;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Sales\CustomerLedger;
use App\Services\Sales\CustomerStatementBuilder;
use App\Services\Sales\CustomerStatementPdf;
use App\Services\Sales\StatementSender;
use App\Services\TenantContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/** G3-02: Statement of Account (page, PDF, email, frozen link, bulk monthly send). */
class CustomerStatementTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $user;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-14 10:00'));

        $this->tenant = Tenant::factory()->create(['name' => 'Kedai Contoh Sdn Bhd', 'email' => 'akaun@kedaicontoh.my']);
        $this->user = $this->memberOf($this->tenant);
        TenantContext::setTenant($this->tenant);
        $this->actingAs($this->user);
    }

    public function test_statement_figures_match_the_ledger(): void
    {
        $c = $this->customer();
        $old = $this->invoice($c, 1000, '2026-09-10');
        $this->receipt($c, 400, '2026-09-20', [$old->id => 400]);
        $inv = $this->invoice($c, 500, '2026-11-05');
        $this->receipt($c, 300, '2026-11-15', [$old->id => 300]);
        $this->creditNote($c, 50, '2026-11-20', $inv);
        $this->invoice($c, 999, '2026-12-01'); // after the period

        $s = app(CustomerStatementBuilder::class)->build($c, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));
        $ledger = app(CustomerLedger::class);

        $this->assertSame($ledger->balanceAsOf($c, Carbon::parse('2026-10-31')), $s['summary']['opening']);
        $this->assertSame(600.0, $s['summary']['opening']);
        $this->assertSame(500.0, $s['summary']['invoiced']);
        $this->assertSame(300.0, $s['summary']['received']);
        $this->assertSame(50.0, $s['summary']['credited']);
        $this->assertSame($ledger->balanceAsOf($c, Carbon::parse('2026-11-30')), $s['summary']['closing']);
        $this->assertSame(750.0, $s['summary']['closing']);
        $this->assertSame(['invoice', 'receipt', 'credit_note'], array_column($s['lines'], 'type'));

        // Open items add up to the same closing balance.
        $this->assertSame(750.0, round(array_sum(array_column($s['open_items'], 'outstanding')) + $s['aging']['unapplied'], 2));
        $this->assertSame(750.0, $s['aging']['total']);
    }

    public function test_default_period_starts_at_the_oldest_unpaid_invoice_month(): void
    {
        $c = $this->customer();
        $paid = $this->invoice($c, 100, '2026-06-03');
        $paid->update(['outstanding_amount' => 0, 'status' => 'paid']);
        $this->invoice($c, 200, '2026-08-17');

        [$from, $to] = app(CustomerStatementBuilder::class)->defaultPeriod($c);
        $this->assertSame('2026-08-01', $from->toDateString());
        $this->assertSame('2026-12-14', $to->toDateString());

        [$from] = app(CustomerStatementBuilder::class)->defaultPeriod($this->customer('Tiada Hutang'));
        $this->assertSame('2026-10-01', $from->toDateString());
    }

    public function test_page_shows_the_statement_with_email_defaults(): void
    {
        $c = $this->customer();
        $this->invoice($c, 1234.5, '2026-11-05');

        $this->get(route('sales.customers.statement', ['customer' => $c, 'from' => '2026-11-01', 'to' => '2026-11-30', 'format' => 'open_items']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Sales/Statements/Show')
                ->where('filters.format', 'open_items')
                ->where('statement.summary.closing', 1234.5)
                ->has('statement.open_items', 1)
                ->where('emailDefaults.ms.subject', 'Penyata Akaun daripada Kedai Contoh Sdn Bhd (01/11/2026 - 30/11/2026)')
                ->where('emailDefaults.en.body', fn ($body) => str_contains($body, 'RM 1,234.50')));
    }

    public function test_pdf_renders_in_malay_and_english(): void
    {
        $c = $this->customer();
        $this->invoice($c, 300, '2026-11-05');
        $data = app(CustomerStatementBuilder::class)->build($c, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));
        $pdf = app(CustomerStatementPdf::class);
        $before = app()->getLocale();

        $ms = $pdf->html($this->tenant, $data, 'ms');
        $this->assertStringContainsString('Penyata Akaun', $ms);
        $this->assertStringContainsString('dalam tempoh 14 hari', $ms);
        $this->assertStringContainsString('300.00', $ms);

        $en = $pdf->html($this->tenant, $data, 'en');
        $this->assertStringContainsString('Statement of Account', $en);
        $this->assertStringContainsString('within 14 days', $en);
        $this->assertSame($before, app()->getLocale(), 'rendering must not change the app locale');

        $this->get(route('sales.customers.statement.pdf', ['customer' => $c, 'locale' => 'en']))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_email_freezes_a_snapshot_and_logs_the_delivery(): void
    {
        Mail::fake();
        $c = $this->customer();
        $this->invoice($c, 500, '2026-11-05');

        $this->post(route('sales.customers.statement.send.email', ['customer' => $c, 'from' => '2026-11-01', 'to' => '2026-11-30', 'locale' => 'en']), [
            'recipient' => 'ali@pelanggan.my',
            'subject' => 'Statement',
            'body' => 'Please see attached.',
            'attach_pdf' => true,
        ])->assertSessionHas('success');

        $statement = CustomerStatement::firstOrFail();
        $this->assertSame('en', $statement->locale);
        $this->assertSame('2026-11-30', $statement->period_to->toDateString());
        $this->assertSame('500.00', (string) $statement->closing_balance);

        $delivery = DocumentDelivery::firstOrFail();
        $this->assertSame('statement', $delivery->purpose);
        $this->assertSame('email', $delivery->channel);
        $this->assertSame('ali@pelanggan.my', $delivery->recipient);
        $this->assertSame($statement->getMorphClass(), $delivery->deliverable_type);
        $this->assertSame($statement->id, $delivery->deliverable_id);
        $this->assertNotNull($delivery->share_id);

        Mail::assertQueued(CustomerStatementMail::class, fn (CustomerStatementMail $m) => $m->statement->is($statement) && $m->deliveryId === $delivery->id);
    }

    public function test_a_real_send_marks_the_delivery_sent_with_the_pdf(): void
    {
        $c = $this->customer();
        $this->invoice($c, 500, '2026-11-05');

        $this->post(route('sales.customers.statement.send.email', ['customer' => $c]), [
            'recipient' => 'ali@pelanggan.my',
            'subject' => 'Penyata Akaun',
            'body' => 'Sila semak.',
        ])->assertSessionHas('success');

        $delivery = DocumentDelivery::firstOrFail();
        $this->assertSame('sent', $delivery->status);

        /** @var Email $email */
        $email = Mail::mailer()->getSymfonyTransport()->messages()->first()->getOriginalMessage();
        $this->assertSame('akaun@kedaicontoh.my', $email->getReplyTo()[0]->getAddress());
        $this->assertStringContainsString('/d/', $email->getHtmlBody());
        $this->assertSame((string) $delivery->id, $email->getHeaders()->get(InvoiceMail::DELIVERY_HEADER)->getBodyAsString());
        $this->assertStringStartsWith('%PDF', $email->getAttachments()[0]->getBody());
    }

    public function test_the_link_shows_the_figures_as_sent_even_after_a_later_receipt(): void
    {
        $c = $this->customer();
        $inv = $this->invoice($c, 800, '2026-12-01');

        $url = $this->postJson(route('sales.customers.statement.link', ['customer' => $c, 'from' => '2026-12-01', 'to' => '2026-12-14']))
            ->assertOk()->json('url');
        $this->assertSame('link', DocumentDelivery::firstOrFail()->channel);

        // Paid later the same day: the live statement changes, the shared one doesn't.
        $this->receipt($c, 800, '2026-12-14', [$inv->id => 800]);
        $this->assertSame(0.0, app(CustomerLedger::class)->balanceAsOf($c, Carbon::parse('2026-12-14')));

        $this->asGuest();
        $this->get($url)
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Public/SharedStatement')
                ->where('statement.summary.closing', 800)
                ->where('statement.customer_name', 'Ali Trading')
                ->missing('statement.customer')
                ->missing('statement.lines.0.id')
                ->where('labels.title', 'Penyata Akaun'));

        $this->get($url.'/pdf')->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertSame(1, DocumentShare::withoutGlobalScope('tenant')->value('view_count'));
    }

    public function test_bulk_send_skips_zero_balance_and_customers_without_email(): void
    {
        Mail::fake();
        $owes = $this->customer('Ali Trading', 'ali@pelanggan.my');
        $this->invoice($owes, 500, '2026-11-05');
        $unticked = $this->customer('Bakri Enterprise', 'bakri@pelanggan.my');
        $this->invoice($unticked, 200, '2026-11-06');
        $noEmail = $this->customer('Chong Hardware', null);
        $this->invoice($noEmail, 300, '2026-11-07');
        $settled = $this->customer('Devi Store', 'devi@pelanggan.my');
        $paid = $this->invoice($settled, 100, '2026-11-08');
        $this->receipt($settled, 100, '2026-11-20', [$paid->id => 100]);
        $this->invoice($this->customer('Eng Lee', 'eng@pelanggan.my'), 900, '2026-12-02'); // after the month

        $candidates = app(StatementSender::class)->monthlyCandidates(Carbon::parse('2026-11-30'));
        $this->assertEqualsCanonicalizing(['Ali Trading', 'Bakri Enterprise', 'Chong Hardware'], array_column($candidates, 'name'));

        $this->get(route('sales.statements.index', ['month' => '2026-11']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Sales/Statements/Index')->has('candidates', 3));

        $this->post(route('sales.statements.send'), [
            'month' => '2026-11',
            'customer_ids' => [$owes->id, $noEmail->id, $settled->id],
            'locale' => 'ms',
            'attach_pdf' => false,
        ])->assertSessionHas('success');

        Mail::assertQueued(CustomerStatementMail::class, 1);
        Mail::assertQueued(CustomerStatementMail::class, fn (CustomerStatementMail $m) => $m->hasTo('ali@pelanggan.my')
            && $m->statement->period_from->toDateString() === '2026-11-01'
            && $m->statement->period_to->toDateString() === '2026-11-30');
        $this->assertSame(1, CustomerStatement::count());
    }

    public function test_monthly_job_runs_only_for_opted_in_companies_and_only_once(): void
    {
        Mail::fake();
        $this->invoice($this->customer('Ali Trading', 'ali@pelanggan.my'), 500, '2026-11-05');

        $this->artisan('statements:send-monthly')->assertSuccessful();
        Mail::assertNothingQueued();

        $this->tenant->update(['settings' => [...($this->tenant->settings ?? []), 'statements' => ['monthly_auto' => true, 'locale' => 'en']]]);
        $this->asGuest(); // the scheduler runs with no user and no tenant

        $this->artisan('statements:send-monthly', ['--month' => '2026-11'])->assertSuccessful();
        $this->artisan('statements:send-monthly', ['--month' => '2026-11'])->assertSuccessful();

        Mail::assertQueued(CustomerStatementMail::class, 1);
        $delivery = DocumentDelivery::withoutGlobalScope('tenant')->firstOrFail();
        $this->assertNull($delivery->sent_by);
        $this->assertSame('auto-statements-2026-11', $delivery->meta['batch']);
        $this->assertSame('en', CustomerStatement::withoutGlobalScope('tenant')->value('locale'));
    }

    public function test_settings_are_saved(): void
    {
        $this->post(route('sales.statements.settings'), ['monthly_auto' => true, 'locale' => 'en'])->assertSessionHas('success');

        $settings = $this->tenant->fresh()->settings;
        $this->assertTrue(data_get($settings, StatementSender::MONTHLY_SETTING));
        $this->assertSame('en', data_get($settings, StatementSender::LOCALE_SETTING));
    }

    public function test_another_company_cannot_see_or_send_this_statement(): void
    {
        Mail::fake();
        $c = $this->customer();

        $other = Tenant::factory()->create();
        TenantContext::setTenant($other);
        $this->actingAs($this->memberOf($other));

        $this->get(route('sales.customers.statement', $c))->assertNotFound();
        $this->get(route('sales.customers.statement.pdf', $c))->assertNotFound();
        $this->post(route('sales.customers.statement.send.email', $c), [
            'recipient' => 'x@y.my', 'subject' => 's', 'body' => 'b',
        ])->assertNotFound();
        Mail::assertNothingQueued();
    }

    // ---- helpers -----------------------------------------------------------------------------------

    private function customer(string $name = 'Ali Trading', ?string $email = 'ali@pelanggan.my'): Customer
    {
        return Customer::factory()->create(['tenant_id' => $this->tenant->id, 'name' => $name, 'company_name' => null, 'email' => $email]);
    }

    private function invoice(Customer $c, float $total, string $date): Invoice
    {
        return Invoice::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $c->id,
            'number' => 'INV-'.(++$this->seq),
            'status' => 'posted',
            'date' => $date,
            'due_date' => $date,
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

    private function creditNote(Customer $c, float $total, string $date, ?Invoice $invoice = null): CreditNote
    {
        return CreditNote::create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $c->id,
            'invoice_id' => $invoice?->id,
            'number' => 'CN-'.(++$this->seq),
            'date' => $date,
            'subtotal' => $total,
            'total' => $total,
            'status' => 'posted',
        ]);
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
