<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\TenantPaymentAccount;
use App\Services\Payments\Chip\ChipException;
use App\Services\Payments\ChipConnectionService;
use App\Services\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * G4-01: Settings → Online payments. The company owner connects the company's own CHIP account
 * (DG-1). The API key is write-only: it is never sent back to the browser, only its last 4 characters.
 * Hidden entirely unless `features.online_payments` is on.
 */
class OnlinePaymentsController extends Controller
{
    public function __construct(private readonly ChipConnectionService $chip) {}

    public function show(): Response
    {
        $this->authorizeOwner();
        $account = $this->account();

        return Inertia::render('Settings/OnlinePayments', [
            'connection' => $account ? [
                'brand_id' => $account->brand_id,
                'api_key_last4' => $account->api_key_last4,
                'is_sandbox' => $account->is_sandbox,
                'status' => $account->status,
                'payment_methods' => $account->payment_methods ?? [],
                'clearing_bank_account_id' => $account->clearing_bank_account_id,
                'last_checked_at' => $account->last_checked_at?->toIso8601String(),
                'last_error' => $account->last_error,
            ] : null,
            'bankAccounts' => BankAccount::where('is_active', true)->orderBy('name')->get(['id', 'name', 'bank_name', 'account_type'])
                ->map(fn (BankAccount $b) => ['id' => $b->id, 'name' => $b->name, 'bank_name' => $b->bank_name, 'is_chip_clearing' => $b->account_type === ChipConnectionService::CLEARING_ACCOUNT_TYPE]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeOwner();
        $existing = $this->account();

        $validated = $request->validate([
            'brand_id' => 'required|string|max:100',
            // Leave blank to keep the saved key (it is never shown again).
            'api_key' => ($existing ? 'nullable' : 'required').'|string|min:20|max:500',
            'is_sandbox' => 'boolean',
            'clearing_bank_account_id' => 'nullable|tenant_exists:bank_accounts,id',
        ]);

        try {
            $this->chip->connect(
                TenantContext::getTenant(),
                $validated['brand_id'],
                filled($validated['api_key'] ?? null) ? $validated['api_key'] : $existing->api_key,
                (bool) ($validated['is_sandbox'] ?? false),
                $validated['clearing_bank_account_id'] ?? null,
                $request->user()->id,
            );
        } catch (ChipException $e) {
            return back()->withErrors(['api_key' => $e->getMessage()])->withInput($request->except('api_key'));
        }

        return back()->with('success', 'Akaun CHIP disambungkan. (CHIP account connected.)');
    }

    public function test(): RedirectResponse
    {
        $this->authorizeOwner();
        $account = $this->account() ?? abort(404);

        $ok = $account->status === TenantPaymentAccount::STATUS_DISABLED
            ? $this->chip->reconnect($account)
            : $this->chip->test($account);

        return $ok
            ? back()->with('success', 'Sambungan CHIP berfungsi. (CHIP connection works.)')
            : back()->with('error', $account->last_error);
    }

    public function destroy(): RedirectResponse
    {
        $this->authorizeOwner();
        $account = $this->account() ?? abort(404);

        $this->chip->disconnect($account);

        return back()->with('success', 'CHIP diputuskan. Pelanggan tidak lagi melihat butang Bayar Sekarang. (CHIP disconnected.)');
    }

    private function account(): ?TenantPaymentAccount
    {
        return TenantPaymentAccount::where('provider', TenantPaymentAccount::PROVIDER_CHIP)->first();
    }

    /** Owner only: this decides where customers' money goes. */
    private function authorizeOwner(): void
    {
        abort_unless(config('features.online_payments'), 404);

        $user = auth()->user();
        abort_unless($user->roleInTenant(TenantContext::getTenantId())?->slug === 'owner', 403, 'Hanya Pemilik boleh menyambung akaun pembayaran. (Only the owner can connect a payment account.)');
    }
}
