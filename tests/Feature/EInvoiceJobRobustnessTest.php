<?php

namespace Tests\Feature;

use App\Contracts\MyInvoisGateway;
use App\Exceptions\MyInvoisValidationException;
use App\Jobs\CheckEInvoiceStatusJob;
use App\Jobs\SubmitEInvoiceJob;
use App\Models\Customer;
use App\Models\EInvoiceDocument;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Notifications\EInvoiceSubmissionFailedNotification;
use App\Services\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Concerns\CreatesTenantMembers;
use Tests\TestCase;

/** P3-12 */
class EInvoiceJobRobustnessTest extends TestCase
{
    use CreatesTenantMembers;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.einvoice_submission' => true]);
        $this->tenant = Tenant::factory()->create();
    }

    private function document(string $status = 'prepared', ?string $uuid = null): EInvoiceDocument
    {
        return TenantContext::run($this->tenant, function () use ($status, $uuid) {
            $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
            $invoice = Invoice::factory()->create(['tenant_id' => $this->tenant->id, 'customer_id' => $customer->id]);

            return EInvoiceDocument::create([
                'tenant_id' => $this->tenant->id, 'invoice_id' => $invoice->id, 'uuid' => $uuid,
                'document_type' => 'invoice', 'status' => $status, 'einvoice_data' => [],
                'submitted_at' => $uuid ? now() : null,
            ]);
        });
    }

    /** A gateway that records the company in context when it is called. */
    private function gateway(callable $submit, ?callable $status = null): MyInvoisGateway
    {
        return new class($submit, $status) implements MyInvoisGateway
        {
            public ?int $tenantSeen = null;

            public function __construct(private $submit, private $status)
            {
            }

            public function submitDocument(EInvoiceDocument $document): array
            {
                $this->tenantSeen = TenantContext::getTenantId();

                return ($this->submit)($document);
            }

            public function checkStatus(string $uuid): array
            {
                return ($this->status)($uuid);
            }

            public function cancelDocument(string $uuid, string $reason): array
            {
                return ['success' => true];
            }

            public function getDocument(string $uuid): array
            {
                return [];
            }

            public function isConfigured(): bool
            {
                return true;
            }
        };
    }

    public function test_job_has_retries_backoff_and_is_unique_per_document(): void
    {
        $job = new SubmitEInvoiceJob($this->document());

        $this->assertSame(5, $job->tries);
        $this->assertSame([60, 300, 900, 3600], $job->backoff);
        $this->assertInstanceOf(ShouldBeUnique::class, $job);
        $this->assertSame((string) $job->document->id, $job->uniqueId());
    }

    public function test_runs_as_the_documents_company_without_a_signed_in_user(): void
    {
        Queue::fake([CheckEInvoiceStatusJob::class]);
        $document = $this->document();
        TenantContext::clear();

        $gateway = $this->gateway(function (EInvoiceDocument $d) {
            $d->update(['uuid' => 'uuid-1', 'status' => 'submitted', 'submitted_at' => now()]);

            return ['success' => true];
        });
        (new SubmitEInvoiceJob($document))->handle($gateway);

        $this->assertSame($this->tenant->id, $gateway->tenantSeen);
        $this->assertNull(TenantContext::getTenantId(), 'context is restored afterwards');
        Queue::assertPushed(CheckEInvoiceStatusJob::class);
    }

    public function test_network_errors_are_rethrown_for_retry_and_do_not_reject(): void
    {
        $document = $this->document();

        try {
            (new SubmitEInvoiceJob($document))->handle($this->gateway(fn () => throw new RuntimeException('cURL error 28: timeout')));
            $this->fail('the network error must reach the queue');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('timeout', $e->getMessage());
        }

        $this->assertSame('prepared', $document->fresh()->status);
    }

    public function test_lhdn_validation_errors_reject_the_document(): void
    {
        $document = $this->document();

        (new SubmitEInvoiceJob($document))->handle($this->gateway(fn () => throw new MyInvoisValidationException('TIN tidak sah')));

        $fresh = TenantContext::run($this->tenant, fn () => $document->fresh());
        $this->assertSame('rejected', $fresh->status);
        $this->assertStringContainsString('TIN tidak sah', (string) $fresh->validation_errors);
    }

    public function test_documents_no_longer_prepared_are_not_sent_again(): void
    {
        $document = $this->document('submitted', 'uuid-1');
        $called = false;

        (new SubmitEInvoiceJob($document))->handle($this->gateway(function () use (&$called) {
            $called = true;

            return ['success' => true];
        }));

        $this->assertFalse($called);
    }

    public function test_after_the_last_retry_the_owner_is_told(): void
    {
        Notification::fake();
        $this->seedRoles();
        $owner = $this->memberWithRole($this->tenant, 'owner');

        (new SubmitEInvoiceJob($this->document()))->failed(new RuntimeException('LHDN 503'));

        Notification::assertSentTo($owner, EInvoiceSubmissionFailedNotification::class, fn ($n) => $n->reason === 'LHDN 503');
    }

    public function test_status_poll_marks_validated_or_waits(): void
    {
        $document = $this->document('submitted', 'uuid-1');

        $pending = (new CheckEInvoiceStatusJob($document))->withFakeQueueInteractions();
        $pending->handle($this->gateway(fn () => [], fn () => ['success' => true, 'status' => 'Submitted']));
        $pending->assertReleased();

        (new CheckEInvoiceStatusJob($document))->withFakeQueueInteractions()
            ->handle($this->gateway(fn () => [], fn () => ['success' => true, 'status' => 'Valid']));

        $fresh = TenantContext::run($this->tenant, fn () => $document->fresh());
        $this->assertSame('validated', $fresh->status);
        $this->assertNotNull($fresh->validated_at);
    }

    public function test_cancel_is_refused_after_72_hours(): void
    {
        $document = $this->document('submitted', 'uuid-1');
        TenantContext::run($this->tenant, fn () => $document->forceFill(['validated_at' => now()->subHours(73)])->save());
        $admin = \App\Models\User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $this->tenant->id]);

        $this->actingAs($admin)->post(route('einvoice.cancel', $document), ['reason' => 'Salah harga'])
            ->assertSessionHas('error');

        $this->assertSame('submitted', TenantContext::run($this->tenant, fn () => $document->fresh()->status));
    }
}
