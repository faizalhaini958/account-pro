{{--
    G0-01: the company's own bank accounts (Settings → Bank Accounts → "Print on invoices").
    Prints nothing when none is ticked: never a placeholder account.
    Expects: $tenantId (int), $holderName (string, fallback account holder).
--}}
@php($paymentAccounts = \App\Models\BankAccount::forDocuments((int) $tenantId))

@if($paymentAccounts->isNotEmpty())
    <div class="mb-6">
        <div class="text-xs uppercase font-bold text-primary mb-2">{{ __('documents.payment_details') }}</div>
        <div class="text-sm text-muted">
            {{ __('documents.pay_to') }}<br>
            @foreach($paymentAccounts as $account)
                <div style="margin-top: 4px;">
                    <strong>{{ $account->account_holder_name ?: $holderName }}</strong><br>
                    {{ __('documents.bank') }}: {{ $account->bank_name }}<br>
                    {{ __('documents.account') }}: {{ $account->account_number }}
                </div>
            @endforeach
        </div>
    </div>
@endif
