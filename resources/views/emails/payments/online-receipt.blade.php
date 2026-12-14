@extends('emails.layout')

{{-- G4-04: confirmation to the customer after an online payment (receipt PDF attached). --}}
@section('content')
<p>Terima kasih. Bayaran anda bagi invois <strong>{{ $invoice->number }}</strong> telah diterima oleh {{ $company->name }}.</p>
<p style="color: #64748b;">Thank you. Your payment for invoice {{ $invoice->number }} has been received by {{ $company->name }}.</p>

<div class="info-box">
    <table style="margin: 0; border: none;">
        <tr>
            <td style="border: none; padding: 4px 12px 4px 0;"><strong>Resit / Receipt</strong></td>
            <td style="border: none; padding: 4px 0;">{{ $receipt->number }}</td>
        </tr>
        <tr>
            <td style="border: none; padding: 4px 12px 4px 0;"><strong>Tarikh / Date</strong></td>
            <td style="border: none; padding: 4px 0;">{{ $receipt->date?->format('d/m/Y') }}</td>
        </tr>
        <tr>
            <td style="border: none; padding: 4px 12px 4px 0;"><strong>Kaedah / Method</strong></td>
            <td style="border: none; padding: 4px 0;">{{ $method }}</td>
        </tr>
        <tr>
            <td style="border: none; padding: 4px 12px 4px 0;"><strong>Jumlah / Amount</strong></td>
            <td style="border: none; padding: 4px 0;"><strong>RM {{ number_format((float) $receipt->amount, 2) }}</strong></td>
        </tr>
    </table>
</div>

<p style="color: #64748b; font-size: 13px;">E-mel ini dihantar oleh {{ $company->name }}. Balas e-mel ini untuk menghubungi mereka. (Sent by {{ $company->name }}. Reply to contact them.)</p>
@endsection
