{{--
    G0-01: the company's own bank accounts (Settings → Bank Accounts → "Print on invoices").
    Prints nothing when none is ticked: never a placeholder account.
    G4-06: an account's uploaded payment QR (e.g. DuitNow QR from the bank) is printed beside it while
    something is still owed, and "Pay online: {link}" when the company takes online payments.
    Expects: $tenantId (int), $holderName (string, fallback account holder).
    Optional: $amountDue (float), $reference (string), $payUrl (?string).
--}}
@php
    $paymentAccounts = \App\Models\BankAccount::forDocuments((int) $tenantId);
    $amountDue = (float) ($amountDue ?? 0);
    $showQr = $amountDue > 0;
@endphp

@if($paymentAccounts->isNotEmpty() || ! empty($payUrl))
    <div class="mb-6">
        <div class="text-xs uppercase font-bold text-primary mb-2">{{ __('documents.payment_details') }}</div>

        @if(! empty($payUrl))
            <div class="text-sm" style="margin-bottom: 8px;">
                <strong>{{ __('documents.pay_online') }}</strong> {{ __('documents.pay_online_methods') }}:<br>
                <span style="color: #2563eb;">{{ $payUrl }}</span>
            </div>
        @endif

        @if($paymentAccounts->isNotEmpty())
            <div class="text-sm text-muted">
                {{ __('documents.pay_to') }}
                @foreach($paymentAccounts as $account)
                    @php($qr = $showQr ? $account->paymentQrDataUri() : null)
                    <table style="margin-top: 6px; width: 100%;">
                        <tr>
                            <td style="vertical-align: top;">
                                <strong>{{ $account->account_holder_name ?: $holderName }}</strong><br>
                                {{ __('documents.bank') }}: {{ $account->bank_name }}<br>
                                {{ __('documents.account') }}: {{ $account->account_number }}
                            </td>
                            @if($qr)
                                <td style="width: 125px; vertical-align: top; text-align: center;">
                                    <img src="{{ $qr }}" alt="{{ $account->payment_qr_label ?: __('documents.payment_qr') }}" style="width: 115px; height: 115px;">
                                    <div style="font-size: 8px; line-height: 1.2;">
                                        {{ $account->payment_qr_label ?: __('documents.payment_qr') }}<br>
                                        {{ empty($reference)
                                            ? __('documents.qr_scan', ['amount' => number_format($amountDue, 2)])
                                            : __('documents.qr_scan_ref', ['amount' => number_format($amountDue, 2), 'reference' => $reference]) }}
                                    </div>
                                </td>
                            @endif
                        </tr>
                    </table>
                @endforeach
            </div>
        @endif
    </div>
@endif
