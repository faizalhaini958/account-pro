<?php

namespace App\Support;

use App\Models\SystemSetting;

/**
 * Site-wide switches for optional app modules, set by the super admin (Admin > Modules).
 *
 * Stored in system_settings under the "modules" group. A module with no stored value is enabled,
 * so a fresh install has everything on. Turning a module off hides its menu items and blocks its
 * routes (see the "module" middleware); its data stays in the database and reports are unchanged.
 */
class Modules
{
    public const GROUP = 'modules';

    /** key => [label, description] */
    public const ALL = [
        'credit_notes' => [
            'label' => 'Credit Notes',
            'description' => 'Sales credit notes issued against customer invoices.',
        ],
        'bills' => [
            'label' => 'Bills',
            'description' => 'Supplier bills (purchase invoices).',
        ],
        'payments' => [
            'label' => 'Payments',
            'description' => 'Payments made to suppliers against bills.',
        ],
        'assets' => [
            'label' => 'Assets',
            'description' => 'Fixed assets, categories, locations, depreciation and maintenance.',
        ],
        'einvoice' => [
            'label' => 'e-Invoice',
            'description' => 'LHDN MyInvois e-Invoice documents and settings.',
        ],
        // G3-03 (DG-11: paid plans). Plans have no feature enforcement yet, so this is the switch.
        'demand_letters' => [
            'label' => 'Letters of Demand',
            'description' => 'Letters of Demand (Surat Tuntutan) issued to customers with overdue invoices.',
        ],
    ];

    public static function enabled(string $key): bool
    {
        if (! array_key_exists($key, self::ALL)) {
            throw new \InvalidArgumentException("Unknown module [{$key}].");
        }

        return (bool) (SystemSetting::getGroup(self::GROUP)[$key] ?? true);
    }

    /** @return array<string, bool> every module key with its current state */
    public static function states(): array
    {
        $stored = SystemSetting::getGroup(self::GROUP);

        return collect(self::ALL)
            ->mapWithKeys(fn ($meta, $key) => [$key => (bool) ($stored[$key] ?? true)])
            ->all();
    }

    /** @param  array<string, bool>  $states */
    public static function save(array $states): void
    {
        foreach (array_keys(self::ALL) as $key) {
            if (array_key_exists($key, $states)) {
                SystemSetting::setValue(self::GROUP, $key, (bool) $states[$key], 'boolean');
            }
        }
    }
}
