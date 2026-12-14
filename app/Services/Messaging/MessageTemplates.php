<?php

namespace App\Services\Messaging;

use App\Models\Invoice;
use App\Models\MessageTemplate;
use Carbon\CarbonInterface;

/**
 * G2-02: the wording of messages to customers, per company, channel and language.
 *
 * Defaults come from lang/{ms,en}/templates.php; a company's edits are rows in message_templates
 * (one per key × channel × locale). Placeholders are written {name}; unknown ones are refused on save
 * so a typo never reaches a customer as "{amout_due}".
 */
final class MessageTemplates
{
    public const KEYS = ['invoice_share', 'invoice_paid', 'reminder_before_due', 'reminder_due', 'reminder_overdue'];

    public const CHANNELS = ['email', 'whatsapp'];

    public const LOCALES = ['ms', 'en'];

    public const PLACEHOLDERS = [
        'customer_name', 'company_name', 'invoice_number', 'invoice_date', 'due_date', 'days_overdue', 'amount_due', 'link',
    ];

    public const MAX_SUBJECT = 200;

    /** WhatsApp previews the link; longer texts get cut off in chat lists and notifications. */
    public const MAX_BODY = ['email' => 5000, 'whatsapp' => 1000];

    /**
     * The company's wording, or the default. Runs in the current tenant context.
     *
     * @return array{subject: ?string, body: string, custom: bool}
     */
    public static function get(string $key, string $channel, string $locale): array
    {
        $row = MessageTemplate::where(compact('key', 'channel', 'locale'))->first();

        if ($row) {
            return ['subject' => $channel === 'email' ? $row->subject : null, 'body' => $row->body, 'custom' => true];
        }

        return [...self::default($key, $channel, $locale), 'custom' => false];
    }

    /** @return array{subject: ?string, body: string} */
    public static function default(string $key, string $channel, string $locale): array
    {
        $base = "templates.{$key}.{$channel}";

        return [
            'subject' => $channel === 'email' ? __("{$base}.subject", [], $locale) : null,
            'body' => __("{$base}.body", [], $locale),
        ];
    }

    /**
     * Template and values in one step.
     *
     * @return array{subject: ?string, body: string}
     */
    public static function renderFor(string $key, string $channel, string $locale, array $values): array
    {
        $template = self::get($key, $channel, $locale);

        return [
            'subject' => $template['subject'] === null ? null : self::render($template['subject'], $values),
            'body' => self::render($template['body'], $values),
        ];
    }

    /**
     * Fills {placeholders}. Placeholders without a value are left as they are (the dialogs keep {link}
     * until the link exists). strtr() makes one pass, so a value containing "{...}" is not re-read.
     */
    public static function render(string $text, array $values): string
    {
        $pairs = [];
        foreach ($values as $name => $value) {
            $pairs['{'.$name.'}'] = (string) $value;
        }

        return strtr($text, $pairs);
    }

    /** @return list<string> placeholder names in $text that aren't known */
    public static function unknownPlaceholders(string $text): array
    {
        preg_match_all('/\{([^{}\s]*)\}/', $text, $matches);

        return array_values(array_unique(array_diff($matches[1], self::PLACEHOLDERS)));
    }

    /**
     * Placeholder values for an invoice. `link` is only set when given.
     * `days_overdue` is never negative (before the due date it is 0).
     */
    public static function valuesFor(Invoice $invoice, string $locale, ?string $link = null, ?CarbonInterface $today = null): array
    {
        $invoice->loadMissing(['customer', 'tenant']);
        $today = ($today ?? now())->copy()->startOfDay();
        $due = $invoice->due_date?->copy()->startOfDay();

        return array_filter([
            'customer_name' => $invoice->customer?->name ?? '',
            'company_name' => $invoice->tenant->name,
            'invoice_number' => $invoice->number,
            'invoice_date' => $invoice->date?->format('d/m/Y') ?? '',
            'due_date' => $due?->format('d/m/Y') ?? __('mail.no_due_date', [], $locale),
            'days_overdue' => $due ? max(0, (int) $due->diffInDays($today, false)) : 0,
            'amount_due' => 'RM '.number_format((float) $invoice->outstanding_amount, 2),
            'link' => $link,
        ], fn ($v) => $v !== null);
    }

    /** The key for sending an invoice: paid invoices get a thank-you instead of "RM 0.00 due". */
    public static function invoiceKey(Invoice $invoice): string
    {
        return $invoice->status === 'paid' ? 'invoice_paid' : 'invoice_share';
    }
}
