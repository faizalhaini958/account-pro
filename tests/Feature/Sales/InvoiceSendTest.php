<?php

namespace Tests\Feature\Sales;

use App\Mail\InvoiceMail;
use App\Models\DocumentDelivery;
use App\Models\DocumentShare;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/** G0-05: Send menu (email, customer link) and the delivery log. */
class InvoiceSendTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create(['name' => 'Kedai Contoh Sdn Bhd', 'email' => 'akaun@kedaicontoh.my']);
        $this->user = $this->memberOf($this->tenant);
        TenantContext::setTenant($this->tenant);
        $this->actingAs($this->user);
    }

    public function test_email_is_queued_with_a_fresh_link_and_logged(): void
    {
        Mail::fake();
        $invoice = $this->invoice();

        $this->post(route('sales.invoices.send.email', $invoice), $this->payload([
            'cc' => 'boss@pelanggan.my',
            'locale' => 'en',
        ]))->assertSessionHas('success');

        $delivery = DocumentDelivery::firstOrFail();
        $this->assertSame('email', $delivery->channel);
        $this->assertSame('invoice', $delivery->purpose);
        $this->assertSame('ali@pelanggan.my', $delivery->recipient);
        $this->assertSame('queued', $delivery->status);
        $this->assertSame($this->user->id, $delivery->sent_by);
        $this->assertSame('boss@pelanggan.my', $delivery->meta['cc']);
        $this->assertNotNull($delivery->share_id);
        $this->assertSame(1, DocumentShare::count());

        Mail::assertQueued(InvoiceMail::class, function (InvoiceMail $mail) use ($invoice, $delivery) {
            return $mail->invoice->is($invoice)
                && $mail->hasTo('ali@pelanggan.my')
                && $mail->hasCc('boss@pelanggan.my')
                && $mail->deliveryId === $delivery->id
                && $mail->attachPdf
                && str_contains((string) $mail->shareUrl, '/d/')
                && $mail->locale === 'en';
        });
    }

    public function test_a_real_send_marks_the_delivery_sent_with_pdf_reply_to_and_link(): void
    {
        $invoice = $this->invoice();

        $this->post(route('sales.invoices.send.email', $invoice), $this->payload(['body' => "Salam Ali,\nSila semak invois."]))
            ->assertSessionHas('success');

        $delivery = DocumentDelivery::firstOrFail();
        $this->assertSame('sent', $delivery->status);
        $this->assertNotNull($delivery->sent_at);

        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        /** @var Email $email */
        $email = $messages->first()->getOriginalMessage();

        $this->assertSame('Invois '.$invoice->number, $email->getSubject());
        $this->assertSame('akaun@kedaicontoh.my', $email->getReplyTo()[0]->getAddress());
        $this->assertStringContainsString('Kedai Contoh Sdn Bhd', $email->getFrom()[0]->getName());
        $this->assertStringContainsString('Sila semak invois.', $email->getHtmlBody());
        $this->assertStringContainsString('/d/', $email->getHtmlBody());
        $this->assertSame((string) $delivery->id, $email->getHeaders()->get(InvoiceMail::DELIVERY_HEADER)->getBodyAsString());

        $attachments = $email->getAttachments();
        $this->assertCount(1, $attachments);
        $this->assertSame('application/pdf', $attachments[0]->getMediaType().'/'.$attachments[0]->getMediaSubtype());
        $this->assertStringStartsWith('%PDF', $attachments[0]->getBody());
    }

    public function test_pdf_can_be_left_out(): void
    {
        $this->post(route('sales.invoices.send.email', $this->invoice()), $this->payload(['attach_pdf' => false]))
            ->assertSessionHas('success');

        $email = Mail::mailer()->getSymfonyTransport()->messages()->first()->getOriginalMessage();
        $this->assertCount(0, $email->getAttachments());
    }

    public function test_a_failed_send_is_recorded(): void
    {
        Mail::fake();
        $this->post(route('sales.invoices.send.email', $this->invoice()), $this->payload())->assertSessionHas('success');
        $delivery = DocumentDelivery::firstOrFail();

        Mail::assertQueued(InvoiceMail::class, function (InvoiceMail $mail) {
            $mail->failed(new \RuntimeException('Connection to smtp.example.com refused'));

            return true;
        });

        $delivery->refresh();
        $this->assertSame('failed', $delivery->status);
        $this->assertStringContainsString('refused', $delivery->error);
    }

    public function test_draft_and_void_invoices_cannot_be_sent(): void
    {
        Mail::fake();

        foreach (['draft', 'void'] as $status) {
            $this->post(route('sales.invoices.send.email', $this->invoice(['status' => $status])), $this->payload())
                ->assertSessionHas('error');
        }

        Mail::assertNothingQueued();
        $this->assertSame(0, DocumentDelivery::count());
        $this->assertSame(0, DocumentShare::count());
    }

    public function test_input_is_validated(): void
    {
        Mail::fake();

        $this->post(route('sales.invoices.send.email', $this->invoice()), $this->payload(['to' => 'not-an-email', 'subject' => '']))
            ->assertSessionHasErrors(['to', 'subject']);

        Mail::assertNothingQueued();
    }

    public function test_another_company_cannot_send_this_invoice(): void
    {
        Mail::fake();
        $invoice = $this->invoice();

        $other = Tenant::factory()->create();
        TenantContext::setTenant($other);
        $this->actingAs($this->memberOf($other));

        $this->post(route('sales.invoices.send.email', $invoice), $this->payload())->assertNotFound();
        Mail::assertNothingQueued();
    }

    public function test_copying_a_customer_link_is_logged(): void
    {
        $invoice = $this->invoice();

        $this->postJson(route('sales.invoices.shares.store', $invoice))->assertCreated();

        $delivery = DocumentDelivery::firstOrFail();
        $this->assertSame('link', $delivery->channel);
        $this->assertSame('sent', $delivery->status);
        $this->assertSame(DocumentShare::firstOrFail()->id, $delivery->share_id);
    }

    public function test_invoice_page_has_email_defaults_and_history(): void
    {
        Mail::fake();
        $invoice = $this->invoice(['outstanding_amount' => 1234.5]);
        $this->post(route('sales.invoices.send.email', $invoice), $this->payload())->assertSessionHas('success');

        $this->get(route('sales.invoices.show', $invoice))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('emailDefaults.ms.subject', 'Invois '.$invoice->number.' daripada Kedai Contoh Sdn Bhd')
                ->where('emailDefaults.en.subject', 'Invoice '.$invoice->number.' from Kedai Contoh Sdn Bhd')
                ->where('emailDefaults.ms.body', fn ($body) => str_contains($body, 'RM 1,234.50'))
                ->has('deliveries', 1)
                ->where('deliveries.0.channel', 'email')
                ->where('deliveries.0.recipient', 'ali@pelanggan.my')
                ->where('deliveries.0.status', 'queued')
                ->where('deliveries.0.link_views', 0));
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'to' => 'ali@pelanggan.my',
            'subject' => 'Invois '.($this->lastInvoice?->number ?? ''),
            'body' => 'Salam, sila lihat invois.',
            'attach_pdf' => true,
            'locale' => 'ms',
        ], $overrides);
    }

    private ?Invoice $lastInvoice = null;

    private function invoice(array $attributes = []): Invoice
    {
        return $this->lastInvoice = Invoice::factory()->create(array_merge([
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
}
