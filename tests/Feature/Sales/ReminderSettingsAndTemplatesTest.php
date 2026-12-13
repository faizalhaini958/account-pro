<?php

namespace Tests\Feature\Sales;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\MessageTemplate;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Messaging\MessageTemplates;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenantMembers;
use Tests\TestCase;

/** G2-02: Settings → Reminders, Settings → Message templates, a customer's messaging settings. */
class ReminderSettingsAndTemplatesTest extends TestCase
{
    use CreatesTenantMembers;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create(['name' => 'Kedai Contoh Sdn Bhd']);
        $this->actingAs($this->superMemberOf($this->tenant));
        TenantContext::setTenant($this->tenant);
    }

    // ---- Settings → Reminders -----------------------------------------------------------------

    public function test_reminder_settings_page_shows_defaults_and_channel_counts(): void
    {
        $this->customer(['email' => 'a@x.my']);
        $this->customer(['email' => null, 'mobile' => '0123456789']);
        $this->customer(['email' => null, 'reminder_channel' => 'none']);

        $this->get(route('master.settings.reminders'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Master/Settings/Reminders')
                ->where('settings.enabled', false)
                ->where('settings.schedule', [-3, 0, 7, 14, 30])
                ->where('settings.attach_pdf', false)
                ->where('settings.document_locale', 'ms')
                ->where('channelCounts.email', 1)
                ->where('channelCounts.whatsapp', 1)
                ->where('channelCounts.none', 1));
    }

    public function test_reminder_settings_are_saved_sorted(): void
    {
        $this->put(route('master.settings.reminders.update'), [
            'enabled' => true,
            'schedule' => [30, -2, 5],
            'attach_pdf' => true,
            'document_locale' => 'en',
        ])->assertSessionHasNoErrors();

        $settings = $this->tenant->fresh()->settings;
        $this->assertTrue($settings['reminders']['payment_reminders']);
        $this->assertSame([-2, 5, 30], $settings['reminders']['schedule']);
        $this->assertTrue($settings['reminders']['attach_pdf']);
        $this->assertSame('en', $settings['document_locale']);
    }

    public function test_reminder_settings_are_validated(): void
    {
        $this->put(route('master.settings.reminders.update'), [
            'enabled' => true,
            'schedule' => [7, 7, 400],
            'attach_pdf' => false,
            'document_locale' => 'fr',
        ])->assertSessionHasErrors(['schedule.0', 'schedule.2', 'document_locale']);

        $this->put(route('master.settings.reminders.update'), [
            'enabled' => true, 'schedule' => [], 'attach_pdf' => false, 'document_locale' => 'ms',
        ])->assertSessionHasErrors('schedule');
    }

    public function test_only_settings_editors_change_reminders(): void
    {
        $this->seedRoles();
        $this->actingAs($this->memberWithRole($this->tenant, 'sales_clerk'));

        $this->get(route('master.settings.reminders'))->assertForbidden();
        $this->put(route('master.settings.reminders.update'), [
            'enabled' => true, 'schedule' => [7], 'attach_pdf' => false, 'document_locale' => 'ms',
        ])->assertForbidden();
    }

    // ---- Settings → Message templates ----------------------------------------------------------

    public function test_templates_page_lists_every_message_with_defaults(): void
    {
        $this->get(route('master.settings.message-templates'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Master/Settings/MessageTemplates')
                ->where('templates.reminder_overdue.email.ms.custom', false)
                ->where('templates.reminder_overdue.email.ms.subject', 'Peringatan bayaran: invois {invoice_number} tertunggak {days_overdue} hari')
                ->where('templates.invoice_share.whatsapp.en.subject', null)
                ->where('templates.invoice_share.whatsapp.en.body', fn ($b) => str_contains($b, '{link}'))
                ->where('placeholders', MessageTemplates::PLACEHOLDERS));
    }

    public function test_a_template_is_saved_used_and_reset(): void
    {
        $invoice = $this->invoice(['outstanding_amount' => 50]);

        $this->put(route('master.settings.message-templates.update'), [
            'key' => 'invoice_share', 'channel' => 'email', 'locale' => 'ms',
            'subject' => 'Invois {invoice_number} ({company_name})',
            'body' => "Hai {customer_name},\r\nbaki {amount_due}.",
        ])->assertSessionHasNoErrors();

        $row = MessageTemplate::sole();
        $this->assertSame("Hai {customer_name},\nbaki {amount_due}.", $row->body);

        // The invoice page's email dialog uses it.
        $this->get(route('sales.invoices.show', $invoice))
            ->assertInertia(fn (Assert $page) => $page
                ->where('emailDefaults.ms.subject', "Invois {$invoice->number} (Kedai Contoh Sdn Bhd)")
                ->where('emailDefaults.ms.body', "Hai Ali Trading,\nbaki RM 50.00.")
                ->where('emailDefaults.en.subject', "Invoice {$invoice->number} from Kedai Contoh Sdn Bhd"));

        $this->delete(route('master.settings.message-templates.destroy'), ['key' => 'invoice_share', 'channel' => 'email', 'locale' => 'ms'])
            ->assertSessionHasNoErrors();
        $this->assertSame(0, MessageTemplate::count());
    }

    public function test_the_whatsapp_dialog_uses_the_company_template(): void
    {
        $invoice = $this->invoice();
        MessageTemplate::create([
            'tenant_id' => $this->tenant->id, 'key' => 'invoice_share', 'channel' => 'whatsapp', 'locale' => 'ms',
            'body' => 'Yo {customer_name}! {link}',
        ]);

        $this->getJson(route('sales.invoices.send.whatsapp.draft', $invoice))
            ->assertJsonPath('messages.ms', 'Yo Ali Trading! {link}')
            ->assertJsonPath('locale', 'ms');
    }

    public function test_unknown_placeholders_and_missing_subject_are_refused(): void
    {
        $this->put(route('master.settings.message-templates.update'), [
            'key' => 'reminder_due', 'channel' => 'email', 'locale' => 'en',
            'subject' => 'Due {invoce_number}',
            'body' => 'Pay {amout_due} by {due_date}',
        ])->assertSessionHasErrors(['subject', 'body']);

        $this->put(route('master.settings.message-templates.update'), [
            'key' => 'reminder_due', 'channel' => 'email', 'locale' => 'en', 'subject' => '', 'body' => 'Hi',
        ])->assertSessionHasErrors('subject');

        $this->put(route('master.settings.message-templates.update'), [
            'key' => 'nope', 'channel' => 'sms', 'locale' => 'fr', 'body' => 'Hi',
        ])->assertSessionHasErrors(['key', 'channel', 'locale']);

        $this->put(route('master.settings.message-templates.update'), [
            'key' => 'reminder_due', 'channel' => 'whatsapp', 'locale' => 'en', 'body' => str_repeat('a', 1001),
        ])->assertSessionHasErrors('body');

        $this->assertSame(0, MessageTemplate::count());
    }

    public function test_templates_belong_to_one_company(): void
    {
        MessageTemplate::create([
            'tenant_id' => $this->tenant->id, 'key' => 'reminder_due', 'channel' => 'email', 'locale' => 'ms',
            'subject' => 'Rahsia', 'body' => 'Rahsia',
        ]);

        $other = Tenant::factory()->create();
        TenantContext::run($other, function () {
            $this->assertFalse(MessageTemplates::get('reminder_due', 'email', 'ms')['custom']);
        });
        $this->assertTrue(MessageTemplates::get('reminder_due', 'email', 'ms')['custom']);
    }

    public function test_render_and_placeholder_checks(): void
    {
        $this->assertSame('Hi {x} and {link}', MessageTemplates::render('Hi {x} and {link}', ['customer_name' => 'A']));
        $this->assertSame('Hi {link}', MessageTemplates::render('Hi {customer_name}', ['customer_name' => '{link}', 'link' => 'L']));
        $this->assertSame(['amout_due'], MessageTemplates::unknownPlaceholders('{amount_due} {amout_due} {amout_due} { not one }'));
    }

    // ---- Customer messaging ----------------------------------------------------------------------

    public function test_customer_messaging_is_saved(): void
    {
        $customer = $this->customer();

        $this->put(route('master.customers.messaging.update', $customer), [
            'mobile' => '019-876 5432',
            'reminder_channel' => 'both',
            'preferred_locale' => 'en',
        ])->assertSessionHasNoErrors();

        $customer->refresh();
        $this->assertSame('019-876 5432', $customer->mobile);
        $this->assertSame('both', $customer->reminder_channel);
        $this->assertSame('en', $customer->preferred_locale);

        $this->put(route('master.customers.messaging.update', $customer), [
            'mobile' => '', 'reminder_channel' => null, 'preferred_locale' => null,
        ])->assertSessionHasNoErrors();

        $customer->refresh();
        $this->assertNull($customer->mobile);
        $this->assertNull($customer->reminder_channel);
        $this->assertNull($customer->preferred_locale);
    }

    public function test_customer_messaging_is_validated(): void
    {
        $customer = $this->customer();

        $this->put(route('master.customers.messaging.update', $customer), [
            'mobile' => '12345', 'reminder_channel' => 'sms', 'preferred_locale' => 'fr',
        ])->assertSessionHasErrors(['reminder_channel', 'preferred_locale']);

        $this->put(route('master.customers.messaging.update', $customer), ['mobile' => '12345'])
            ->assertSessionHasErrors('mobile');
    }

    public function test_another_company_cannot_change_a_customer(): void
    {
        $customer = $this->customer();
        $other = Tenant::factory()->create();
        TenantContext::setTenant($other);
        $this->actingAs($this->superMemberOf($other));

        $this->put(route('master.customers.messaging.update', $customer), ['reminder_channel' => 'none'])->assertNotFound();
        $this->assertNull($customer->fresh()->reminder_channel);
    }

    private function superMemberOf(Tenant $tenant): User
    {
        $user = User::factory()->create(['is_super_admin' => true, 'current_tenant_id' => $tenant->id]);
        $user->tenants()->attach($tenant->id, ['is_active' => true]);

        return $user;
    }

    private function customer(array $attributes = []): Customer
    {
        return Customer::factory()->create(array_merge([
            'tenant_id' => $this->tenant->id,
            'name' => 'Ali Trading',
            'email' => 'ali@pelanggan.my',
            'phone' => null,
            'mobile' => null,
            'is_active' => true,
        ], $attributes));
    }

    private function invoice(array $attributes = []): Invoice
    {
        return Invoice::factory()->create(array_merge([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer()->id,
            'status' => 'posted',
            'total' => 100,
            'paid_amount' => 0,
            'outstanding_amount' => 100,
        ], $attributes));
    }
}
