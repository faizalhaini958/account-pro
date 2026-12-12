<?php

namespace App\Support;

use Illuminate\Support\Facades\Mail;

/**
 * Applies the admin SMTP settings (system_settings group "smtp") to the
 * mail config.
 *
 * Laravel 12 ignores the old `encryption` key and picks the scheme from the
 * port alone, so the admin "Encryption" choice is mapped here onto the
 * options Symfony Mailer reads:
 *
 *   ssl  → smtps (implicit TLS, usually port 465)
 *   tls  → smtp + STARTTLS required (usually port 587; fails if the server
 *          does not offer STARTTLS instead of sending in clear text)
 *   null → smtp with STARTTLS turned off (plain text, e.g. a local relay)
 *
 * Port 465 always means implicit TLS, whatever was chosen.
 */
class MailSettings
{
    /**
     * @param  array<string, mixed>  $settings
     */
    public static function apply(array $settings, ?int $timeout = null): void
    {
        $port = (int) ($settings['mail_port'] ?? config('mail.mailers.smtp.port'));
        $encryption = $settings['mail_encryption'] ?? 'tls';

        $implicitTls = $encryption === 'ssl' || $port === 465;

        $config = [
            'mail.default' => $settings['mail_driver'] ?? config('mail.default'),
            'mail.mailers.smtp.host' => $settings['mail_host'] ?? config('mail.mailers.smtp.host'),
            'mail.mailers.smtp.port' => $port,
            'mail.mailers.smtp.username' => $settings['mail_username'] ?? config('mail.mailers.smtp.username'),
            'mail.mailers.smtp.password' => $settings['mail_password'] ?? config('mail.mailers.smtp.password'),
            'mail.mailers.smtp.scheme' => $implicitTls ? 'smtps' : 'smtp',
            'mail.mailers.smtp.require_tls' => ! $implicitTls && $encryption === 'tls',
            'mail.mailers.smtp.auto_tls' => $implicitTls || $encryption !== 'null',
            'mail.from.address' => $settings['mail_from_address'] ?? config('mail.from.address'),
            'mail.from.name' => $settings['mail_from_name'] ?? config('mail.from.name'),
        ];

        if ($timeout !== null) {
            $config['mail.mailers.smtp.timeout'] = $timeout;
        }

        config($config);

        // A mailer built before this call would keep the old settings.
        Mail::purge('smtp');
    }
}
