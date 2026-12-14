<?php

namespace App\Services\Payments;

use App\Models\BankAccount;
use App\Models\ChartOfAccount;
use App\Models\Tenant;
use App\Models\TenantPaymentAccount;
use App\Services\Payments\Chip\ChipClient;
use App\Services\Payments\Chip\ChipException;
use Illuminate\Support\Facades\DB;

/**
 * G4-01: connect, test and disconnect a company's own CHIP account (DG-1).
 *
 * - Credentials are tested (public key + payment methods) BEFORE anything is saved, so a typo never
 *   replaces a working connection. Only a passing test saves, with status `active`.
 * - Receipts from CHIP go gross to a clearing account (DG-3): by default an auto-created
 *   "CHIP Clearing" bank account on a new GL asset account (code 1150, or the next free code).
 *   The clerk records CHIP's payout transfer and fee when CHIP settles.
 *
 * Call inside the tenant's context.
 */
class ChipConnectionService
{
    public const CLEARING_ACCOUNT_TYPE = 'chip_clearing';

    public const CLEARING_GL_CODE = '1150';

    /**
     * Test the credentials, then save them as the company's active connection.
     *
     * @throws ChipException when the test fails (nothing is saved)
     */
    public function connect(Tenant $tenant, string $brandId, string $apiKey, bool $sandbox, ?int $clearingBankAccountId, int $userId): TenantPaymentAccount
    {
        $brandId = trim($brandId);
        $apiKey = trim($apiKey);
        ['public_key' => $publicKey, 'methods' => $methods] = $this->probe($brandId, $apiKey, $sandbox);

        return DB::transaction(function () use ($tenant, $brandId, $apiKey, $sandbox, $clearingBankAccountId, $userId, $publicKey, $methods) {
            $clearing = $clearingBankAccountId
                ? BankAccount::where('is_active', true)->findOrFail($clearingBankAccountId)
                : $this->ensureClearingAccount($tenant);

            return TenantPaymentAccount::updateOrCreate(
                ['tenant_id' => $tenant->id, 'provider' => TenantPaymentAccount::PROVIDER_CHIP],
                [
                    'brand_id' => $brandId,
                    'api_key' => $apiKey,
                    'api_key_last4' => substr($apiKey, -4),
                    'public_key' => $publicKey,
                    'is_sandbox' => $sandbox,
                    'clearing_bank_account_id' => $clearing->id,
                    'payment_methods' => $methods,
                    'status' => TenantPaymentAccount::STATUS_ACTIVE,
                    'last_checked_at' => now(),
                    'last_error' => null,
                    'connected_by' => $userId,
                ],
            );
        });
    }

    /**
     * Re-test the saved credentials. Refreshes the public key and methods; a failure marks the
     * connection `error` (Pay now stops offering it) until a later test passes.
     */
    public function test(TenantPaymentAccount $account): bool
    {
        try {
            ['public_key' => $publicKey, 'methods' => $methods] = $this->probe($account->brand_id, $account->api_key, $account->is_sandbox);
        } catch (ChipException $e) {
            if ($account->status !== TenantPaymentAccount::STATUS_DISABLED) {
                $account->status = TenantPaymentAccount::STATUS_ERROR;
            }
            $account->forceFill(['last_checked_at' => now(), 'last_error' => $e->getMessage()])->save();

            return false;
        }

        $account->forceFill([
            'public_key' => $publicKey,
            'payment_methods' => $methods,
            'status' => $account->status === TenantPaymentAccount::STATUS_DISABLED ? TenantPaymentAccount::STATUS_DISABLED : TenantPaymentAccount::STATUS_ACTIVE,
            'last_checked_at' => now(),
            'last_error' => null,
        ])->save();

        return true;
    }

    /** Stops offering Pay now. The key stays (encrypted) so reconnecting needs only a passing test. */
    public function disconnect(TenantPaymentAccount $account): void
    {
        $account->update(['status' => TenantPaymentAccount::STATUS_DISABLED]);
        // G4-03: unpaid purchases are no longer offered. One a customer already has open may still
        // be paid at CHIP; the webhook (G4-04) records it for review.
        app(PayNowService::class)->cancelOpenFor($account);
    }

    /** Re-enable a disabled connection after a passing test. */
    public function reconnect(TenantPaymentAccount $account): bool
    {
        $account->status = TenantPaymentAccount::STATUS_ERROR;

        return $this->test($account);
    }

    /** The company's "CHIP Clearing" bank account, created with its GL account on first use. */
    public function ensureClearingAccount(Tenant $tenant): BankAccount
    {
        $existing = BankAccount::where('account_type', self::CLEARING_ACCOUNT_TYPE)->where('is_active', true)->first();
        if ($existing) {
            return $existing;
        }

        $gl = ChartOfAccount::where('name', 'CHIP Clearing')->where('type', 'asset')->first()
            ?? ChartOfAccount::create([
                'tenant_id' => $tenant->id,
                'code' => $this->freeCode(),
                'name' => 'CHIP Clearing',
                'type' => 'asset',
                'subtype' => 'bank',
                'parent_id' => ChartOfAccount::where('code', '1100')->value('id'),
                'description' => 'Online payments received through CHIP, until CHIP pays them out to the bank.',
                'is_active' => true,
            ]);

        return BankAccount::create([
            'tenant_id' => $tenant->id,
            'name' => 'CHIP Clearing',
            'bank_name' => 'CHIP',
            'account_number' => 'CHIP',
            'account_type' => self::CLEARING_ACCOUNT_TYPE,
            'account_id' => $gl->id,
            'opening_balance' => 0,
            'is_active' => true,
            'show_on_documents' => false,
        ]);
    }

    /** @return array{public_key: string, methods: list<string>} */
    private function probe(string $brandId, string $apiKey, bool $sandbox): array
    {
        $client = new ChipClient($brandId, $apiKey, $sandbox);

        return ['public_key' => $client->getPublicKey(), 'methods' => $client->paymentMethods()];
    }

    private function freeCode(): string
    {
        $taken = ChartOfAccount::where('code', 'like', '115%')->pluck('code')->all();
        foreach (['1150', '1151', '1152', '1153', '1154', '1155', '1156', '1157', '1158', '1159'] as $code) {
            if (! in_array($code, $taken, true)) {
                return $code;
            }
        }

        return '1150-CHIP';
    }
}
