<?php

namespace App\Services\Messaging;

use App\Models\Customer;
use App\Support\Phone;

/**
 * G2-01: WhatsApp click-to-chat links (https://wa.me/<number>?text=<text>). Free, needs no Meta
 * account, and the message goes from the company's own WhatsApp, which customers trust.
 *
 * With no usable number the link is https://wa.me/?text=… and the user picks the contact in WhatsApp.
 */
final class WhatsAppLink
{
    public const BASE = 'https://wa.me/';

    /**
     * The customer's WhatsApp number in E.164, or null. The mobile number comes first: `phone` (and
     * the `phone_e164` derived from it by E0-03) is often an office landline.
     */
    public static function numberFor(Customer $customer): ?string
    {
        return Phone::toE164($customer->mobile) ?? Phone::toE164($customer->phone);
    }

    public static function forCustomer(Customer $customer, string $text): string
    {
        return self::to(self::numberFor($customer), $text);
    }

    /** @param  string|null  $number  any format Phone::toE164() reads; unreadable means "choose in WhatsApp" */
    public static function to(?string $number, string $text): string
    {
        $digits = ltrim((string) Phone::toE164($number), '+');

        // wa.me wants digits only (no +, spaces or dashes). rawurlencode keeps spaces as %20, not "+".
        return self::BASE.$digits.'?text='.rawurlencode(self::normalise($text));
    }

    /** Unix newlines, no trailing whitespace: what WhatsApp shows is what the user saw. */
    private static function normalise(string $text): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $text));
    }
}
