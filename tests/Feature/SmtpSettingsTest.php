<?php

namespace Tests\Feature;

use App\Models\SystemSetting;
use App\Models\User;
use App\Support\MailSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Tests\TestCase;

class SmtpSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function transportFor(string $encryption, int $port): EsmtpTransport
    {
        MailSettings::apply([
            'mail_driver' => 'smtp',
            'mail_host' => 'smtp.example.com',
            'mail_port' => $port,
            'mail_encryption' => $encryption,
        ]);

        return Mail::mailer('smtp')->getSymfonyTransport();
    }

    public function test_starttls_is_required_on_587(): void
    {
        $transport = $this->transportFor('tls', 587);

        $this->assertFalse($transport->getStream()->isTLS());
        $this->assertTrue($transport->isTlsRequired());
        $this->assertTrue($transport->isAutoTls());
    }

    public function test_ssl_uses_implicit_tls(): void
    {
        $this->assertTrue($this->transportFor('ssl', 465)->getStream()->isTLS());
        $this->assertTrue($this->transportFor('ssl', 2465)->getStream()->isTLS());
    }

    public function test_port_465_always_uses_implicit_tls(): void
    {
        $this->assertTrue($this->transportFor('tls', 465)->getStream()->isTLS());
    }

    public function test_none_turns_starttls_off(): void
    {
        $transport = $this->transportFor('null', 25);

        $this->assertFalse($transport->getStream()->isTLS());
        $this->assertFalse($transport->isAutoTls());
        $this->assertFalse($transport->isTlsRequired());
    }

    public function test_send_test_email_uses_the_typed_address(): void
    {
        SystemSetting::setValue('smtp', 'mail_driver', 'array');
        SystemSetting::setValue('smtp', 'mail_from_address', 'noreply@example.com');
        SystemSetting::clearGroupCache('smtp');

        $admin = User::factory()->create(['is_super_admin' => true]);

        $this->actingAs($admin)
            ->post(route('admin.settings.smtp.test'), ['test_email' => 'someone@example.com'])
            ->assertSessionHas('success')
            ->assertSessionHasNoErrors();

        $sent = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $sent);
        $this->assertSame('someone@example.com', $sent[0]->getEnvelope()->getRecipients()[0]->getAddress());
    }

    public function test_send_failure_is_reported_back(): void
    {
        SystemSetting::setValue('smtp', 'mail_driver', 'smtp');
        SystemSetting::setValue('smtp', 'mail_host', '127.0.0.1');
        SystemSetting::setValue('smtp', 'mail_port', 1, 'integer');
        SystemSetting::setValue('smtp', 'mail_from_address', 'noreply@example.com');
        SystemSetting::clearGroupCache('smtp');

        $admin = User::factory()->create(['is_super_admin' => true]);

        $this->actingAs($admin)
            ->post(route('admin.settings.smtp.test'), ['test_email' => 'someone@example.com'])
            ->assertSessionHas('error', fn ($msg) => str_starts_with($msg, 'Failed to send test email:'));
    }
}
