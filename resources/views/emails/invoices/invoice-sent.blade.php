@extends('emails.layout')

{{-- G0-05: invoice emailed from the invoice page. $body is the sender's message (plain text). --}}
@section('content')
<p>{!! nl2br(e($body)) !!}</p>

<div class="info-box">
    <table style="margin: 0; border: none;">
        <tr>
            <td style="border: none; padding: 4px 12px 4px 0;"><strong>{{ __('mail.invoice_number') }}</strong></td>
            <td style="border: none; padding: 4px 0;">{{ $invoice->number }}</td>
        </tr>
        <tr>
            <td style="border: none; padding: 4px 12px 4px 0;"><strong>{{ __('mail.invoice_date') }}</strong></td>
            <td style="border: none; padding: 4px 0;">{{ $invoice->date?->format('d/m/Y') }}</td>
        </tr>
        @if($invoice->due_date)
        <tr>
            <td style="border: none; padding: 4px 12px 4px 0;"><strong>{{ __('mail.due_date') }}</strong></td>
            <td style="border: none; padding: 4px 0;">{{ $invoice->due_date->format('d/m/Y') }}</td>
        </tr>
        @endif
        <tr>
            <td style="border: none; padding: 4px 12px 4px 0;"><strong>{{ __('mail.amount_due') }}</strong></td>
            <td style="border: none; padding: 4px 0;"><strong>RM {{ number_format((float) $invoice->outstanding_amount, 2) }}</strong></td>
        </tr>
    </table>
</div>

@if($shareUrl)
<p style="text-align: center;">
    <a href="{{ $shareUrl }}" class="button">{{ __('mail.view_invoice') }}</a>
</p>
@endif

<p style="color: #64748b; font-size: 13px;">{{ __('mail.sent_by', ['company' => $company->name]) }}</p>
@endsection
