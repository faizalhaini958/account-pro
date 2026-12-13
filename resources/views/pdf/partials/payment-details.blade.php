{{--
    G0-01: the company's own bank accounts (Settings → Bank Accounts → "Print on invoices").
    Prints nothing when none is ticked: never a placeholder account.
    Expects: $tenantId (int), $holderName (string, fallback account holder).
--}}
@php($paymentAccounts = \App\Models\BankAccount::forDocuments((int) $tenantId))

@if($paymentAccounts->isNotEmpty())
    <div class="mb-6">
        <div class="text-xs uppercase font-bold text-primary mb-2">Payment Details</div>
        <div class="text-sm text-muted">
            Please make payment to:<br>
            @foreach($paymentAccounts as $account)
                <div style="margin-top: 4px;">
                    <strong>{{ $account->account_holder_name ?: $holderName }}</strong><br>
                    Bank: {{ $account->bank_name }}<br>
                    Account: {{ $account->account_number }}
                </div>
            @endforeach
        </div>
    </div>
@endif
