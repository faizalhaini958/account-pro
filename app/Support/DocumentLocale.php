<?php

namespace App\Support;

use App\Models\Customer;
use App\Models\Tenant;
use App\Services\TenantContext;

/**
 * The language of what a customer receives (messages now; PDFs with G0-03): the customer's own
 * choice, else the company's document language, else Bahasa Melayu.
 *
 * G2-02 brings only what reminders need: `customers.preferred_locale` and the tenant setting
 * `document_locale`. G0-03 adds translated PDFs and moves the company setting to Settings → Profile.
 */
final class DocumentLocale
{
    public const LOCALES = ['ms', 'en'];

    public const DEFAULT = 'ms';

    public const SETTING = 'document_locale';

    public static function for(?Customer $customer, ?Tenant $tenant = null): string
    {
        if ($customer && in_array($customer->preferred_locale, self::LOCALES, true)) {
            return $customer->preferred_locale;
        }

        return self::forTenant($tenant ?? $customer?->tenant ?? TenantContext::getTenant());
    }

    public static function forTenant(?Tenant $tenant): string
    {
        $locale = data_get($tenant?->settings, self::SETTING);

        return in_array($locale, self::LOCALES, true) ? $locale : self::DEFAULT;
    }
}
