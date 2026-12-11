<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when a posting needs a GL account role that the tenant has not mapped
 * and that cannot be found by subtype. Posting must fail instead of guessing.
 */
class MissingGlAccountException extends RuntimeException
{
    public const ROLE_LABELS = [
        'ar_account' => 'Akaun Belum Terima (AR)',
        'ap_account' => 'Akaun Belum Bayar (AP)',
        'sales_account' => 'Hasil Jualan',
        'tax_payable' => 'Cukai Jualan & Perkhidmatan Belum Bayar (SST)',
        'tax_input' => 'Cukai Input',
        'inventory' => 'Inventori',
        'cogs_account' => 'Kos Barang Dijual (COGS)',
        'sales_returns_account' => 'Pulangan Jualan',
    ];

    public function __construct(public readonly string $role, public readonly ?int $tenantId = null)
    {
        $label = self::ROLE_LABELS[$role] ?? $role;

        parent::__construct(
            "Akaun GL untuk {$label} belum ditetapkan. Sila tetapkan di Tetapan Syarikat → Akaun GL. "
            ."(GL account for {$role} is not configured. Set it in Company Settings → GL Accounts.)"
        );
    }
}
