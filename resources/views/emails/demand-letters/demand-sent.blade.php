@extends('emails.layout')

{{-- G3-03: Letter of Demand email. $body is the sender's message (plain text); the letter is attached. --}}
@section('content')
<p>{!! nl2br(e($body)) !!}</p>

<div class="info-box">
    <table style="margin: 0; border: none;">
        <tr>
            <td style="border: none; padding: 4px 12px 4px 0;"><strong>{{ __('demand.reference') }}</strong></td>
            <td style="border: none; padding: 4px 0;">{{ $letter->number }}</td>
        </tr>
        <tr>
            <td style="border: none; padding: 4px 12px 4px 0;"><strong>{{ __('demand.amount_demanded') }}</strong></td>
            <td style="border: none; padding: 4px 0;"><strong>RM {{ number_format((float) $letter->amount, 2) }}</strong></td>
        </tr>
        <tr>
            <td style="border: none; padding: 4px 12px 4px 0;"><strong>{{ __('demand.pay_by') }}</strong></td>
            <td style="border: none; padding: 4px 0;">{{ $letter->deadline_on->format('d/m/Y') }}</td>
        </tr>
    </table>
</div>

@if($shareUrl)
<p style="text-align: center;">
    <a href="{{ $shareUrl }}" class="button">{{ __('demand.view_letter') }}</a>
</p>
@endif

<p style="color: #64748b; font-size: 13px;">{{ __('demand.sent_by', ['company' => $company->name]) }}</p>
@endsection
