<?php

namespace App\Support;

use App\Models\SystemSetting;

/**
 * Site-wide switches for optional app modules, set by the super admin (Admin > Modules).
 *
 * Stored in system_settings under the "modules" group. A module with no stored value uses its
 * `default` (on unless the module says otherwise), so a fresh install has everything on except
 * modules that must be switched on deliberately (Letters of Demand, DG-10). Turning a module off hides its menu items and blocks its
 * routes (see the "module" middleware); its data stays in the database and reports are unchanged.
 */
class Modules
{
    public const GROUP = 'modules';

    /** key => [label, description, default (optional, true when absent)] */
    public const ALL = [
        'credit_notes' => [
            'label' => 'Credit Notes',
            'description' => 'Sales credit notes issued against customer invoices.',
        ],
        'bills' => [
            'label' => 'Credit Purchase',
            'description' => 'Purchases from suppliers on credit (supplier bills), paid later.',
        ],
        'payments' => [
            'label' => 'Payments',
            'description' => 'Payments made to suppliers against credit purchases.',
        ],
        'assets' => [
            'label' => 'Assets',
            'description' => 'Fixed assets, categories, locations, depreciation and maintenance.',
        ],
        'einvoice' => [
            'label' => 'e-Invoice',
            'description' => 'LHDN MyInvois e-Invoice documents and settings.',
        ],
        // G3-03. DG-10: OFF until a Malaysian lawyer has reviewed the BM/EN letter wording
        // (lang/*/demand.php); the super admin switches it on here. DG-11 (paid plans) also rides on it.
        'demand_letters' => [
            'label' => 'Letters of Demand',
            'description' => 'Letters of Demand (Surat Tuntutan) issued to customers with overdue invoices. Off by default: turn on only after the letter wording has been reviewed by a lawyer (DG-10).',
            'default' => false,
        ],
        // G4-01 (DG-11: paid plans). Plans have no feature enforcement yet, so this is the switch.
        'online_payments' => [
            'label' => 'Online Payments',
            'description' => 'Companies connect their own CHIP account so customers can pay invoices online.',
        ],
        'whatsapp_reminders' => [
            'label' => 'WhatsApp Reminders',
            'description' => 'The WhatsApp reminder queue under Sales. Email payment reminders remain available.',
            'default' => false,
        ],
    ];

    public static function enabled(string $key): bool
    {
        if (! array_key_exists($key, self::ALL)) {
            throw new \InvalidArgumentException("Unknown module [{$key}].");
        }

        return (bool) (SystemSetting::getGroup(self::GROUP)[$key] ?? self::default($key));
    }

    /** What a module is when the super admin has never set it. */
    public static function default(string $key): bool
    {
        return (bool) (self::ALL[$key]['default'] ?? true);
    }

    /** @return array<string, bool> every module key with its current state */
    public static function states(): array
    {
        $stored = SystemSetting::getGroup(self::GROUP);

        return collect(self::ALL)
            ->mapWithKeys(fn ($meta, $key) => [$key => (bool) ($stored[$key] ?? self::default($key))])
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
