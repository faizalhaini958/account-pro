<?php

namespace Tests\Feature;

use App\Contracts\MyInvoisGateway;
use App\Jobs\SubmitEInvoiceJob;
use App\Models\EInvoiceDocument;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Models\User;
use App\Services\MockMyInvoisGateway;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** P1-04 */
class EInvoiceFeatureFlagTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        config(['features.einvoice_submission' => false]);
        $this->tenant = Tenant::factory()->create();
        TenantContext::setTenant($this->tenant);
        $user = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $this->tenant->id]);
        $user->tenants()->attach($this->tenant->id, ['is_active' => true]);
        $this->actingAs($user);
    }

    public function test_gateway_interface_is_bound_to_the_mock(): void
    {
        $this->assertInstanceOf(MockMyInvoisGateway::class, app(MyInvoisGateway::class));
    }

    public function test_submit_is_forbidden_and_nothing_changes_when_the_flag_is_off(): void
    {
        Queue::fake();
        $document = $this->document('prepared');

        $this->post(route('einvoice.submit', $document))->assertForbidden();
        $this->post(route('einvoice.batch-submit'), ['document_ids' => [$document->id]])->assertForbidden();

        Queue::assertNothingPushed();
        $this->assertSame('prepared', $document->fresh()->status);
        $this->assertNull($document->fresh()->uuid);
    }

    public function test_check_status_and_cancel_are_forbidden_when_the_flag_is_off(): void
    {
        $document = $this->document('submitted', 'mock-uuid-1');
        $document->forceFill(['submitted_at' => now()->subHour()])->saveQuietly();

        $this->post(route('einvoice.check-status', $document))->assertForbidden();
        $this->post(route('einvoice.cancel', $document), ['reason' => 'x'])->assertForbidden();

        $this->assertSame('submitted', $document->fresh()->status, 'the mock must not mark it validated');
    }

    public function test_a_queued_job_does_not_submit_when_the_flag_is_off(): void
    {
        $document = $this->document('prepared');

        (new SubmitEInvoiceJob($document))->handle(app(MyInvoisGateway::class));

        $this->assertSame('prepared', $document->fresh()->status);
        $this->assertNull($document->fresh()->uuid);
    }

    public function test_pages_receive_the_flag(): void
    {
        $this->get(route('einvoice.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('features.einvoice_submission', false)->etc());
    }

    public function test_submit_is_allowed_when_the_flag_is_on(): void
    {
        config(['features.einvoice_submission' => true]);
        Queue::fake();
        $document = $this->document('prepared');

        $this->post(route('einvoice.submit', $document))->assertRedirect();

        Queue::assertPushed(SubmitEInvoiceJob::class);
    }

    public function test_reset_command_puts_mock_filed_documents_back_to_prepared(): void
    {
        $validated = $this->document('validated', 'mock-uuid-2');
        $prepared = $this->document('prepared');

        $this->artisan('einvoice:reset-mock-submissions')->assertSuccessful();
        $this->assertSame('validated', $validated->fresh()->status, 'dry run changes nothing');

        $this->artisan('einvoice:reset-mock-submissions', ['--apply' => true])->assertSuccessful();

        $this->assertSame('prepared', $validated->fresh()->status);
        $this->assertNull($validated->fresh()->uuid);
        $this->assertSame('prepared', $prepared->fresh()->status);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'einvoice_mock_reset')->count());

        foreach (glob(storage_path('app/repairs/reset-mock-einvoice-*.json')) ?: [] as $file) {
            @unlink($file);
        }
    }

    private function document(string $status, ?string $uuid = null): EInvoiceDocument
    {
        $invoice = Invoice::factory()->create(['tenant_id' => $this->tenant->id, 'status' => 'posted']);

        return EInvoiceDocument::withoutEvents(fn () => EInvoiceDocument::create([
            'tenant_id' => $this->tenant->id,
            'invoice_id' => $invoice->id,
            'uuid' => $uuid,
            'document_type' => 'invoice',
            'status' => $status,
            'einvoice_data' => [],
        ]));
    }
}
