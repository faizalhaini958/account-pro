@extends('emails.layout')

{{-- G3-02: Statement of Account email. $body is the sender's message (plain text); $s the frozen statement. --}}
@section('content')
<p>{!! nl2br(e($body)) !!}</p>

<div class="info-box">
    <table style="margin: 0; border: none;">
        <tr>
            <td style="border: none; padding: 4px 12px 4px 0;"><strong>{{ __('statement.period') }}</strong></td>
            <td style="border: none; padding: 4px 0;">{{ __('statement.period_range', ['from' => \Carbon\Carbon::parse($s['from'])->format('d/m/Y'), 'to' => \Carbon\Carbon::parse($s['to'])->format('d/m/Y')]) }}</td>
        </tr>
        <tr>
            <td style="border: none; padding: 4px 12px 4px 0;"><strong>{{ __('statement.closing_balance') }}</strong></td>
            <td style="border: none; padding: 4px 0;"><strong>RM {{ number_format((float) $s['summary']['closing'], 2) }}</strong></td>
        </tr>
    </table>
</div>

@if($shareUrl)
<p style="text-align: center;">
    <a href="{{ $shareUrl }}" class="button">{{ __('statement.view_statement') }}</a>
</p>
@endif

<p style="color: #64748b; font-size: 13px;">{{ __('statement.sent_by', ['company' => $company->name]) }}</p>
@endsection
