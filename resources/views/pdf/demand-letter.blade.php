@extends('pdf.layouts.master')

{{--
    G3-03: Letter of Demand. Everything comes from the frozen $letter (invoices, details); rendered
    once at issue in the letter's language and stored. ⚠ DG-10: wording in lang/*/demand.php is to be
    reviewed by a lawyer before release.
--}}
@php
    $d = $letter->details;
    $company = $d['company'];
    $customer = $d['customer'];
    $fmtDate = fn ($v) => \Carbon\Carbon::parse($v)->format('d/m/Y');
    $amount = number_format((float) $letter->amount, 2);
@endphp

@section('title', __('demand.title').' '.$letter->number)

{{-- A letter, not a report: no "Generated on" footer from the shared layout. --}}
@section('styles')
    <style>.footer { display: none; }</style>
@endsection

@section('content')
    {{-- Letterhead --}}
    <table width="100%" style="border-bottom: 2px solid #1e293b; padding-bottom: 8px;">
        <tr>
            <td width="60%" style="vertical-align: top;">
                @if($tenant?->logo_path)
                    <img src="{{ public_path('storage/' . $tenant->logo_path) }}" alt="{{ $company['name'] }}" style="max-height: 55px; max-width: 200px; margin-bottom: 4px;"><br>
                @endif
                <span style="font-size: 16px; font-weight: bold;">{{ $company['name'] }}</span>
                @if($company['registration'] ?? null)
                    <span class="text-xs text-muted">({{ $company['registration'] }})</span>
                @endif
            </td>
            <td width="40%" style="text-align: right; vertical-align: top;" class="text-xs text-muted">
                @foreach($company['address'] as $line){{ $line }}<br>@endforeach
                @if($company['phone'])Tel: {{ $company['phone'] }}<br>@endif
                @if($company['email']){{ $company['email'] }}@endif
            </td>
        </tr>
    </table>

    <table width="100%" style="margin-top: 16px;" class="text-sm">
        <tr>
            <td>{{ __('demand.reference') }}: <strong>{{ $letter->number }}</strong></td>
            <td style="text-align: right;">{{ __('demand.date') }}: {{ $fmtDate($letter->issued_on) }}</td>
        </tr>
    </table>

    <div class="text-sm" style="margin-top: 12px; font-weight: bold;">{{ __('demand.delivery_mode') }}</div>

    <div class="text-sm" style="margin-top: 12px; line-height: 1.4;">
        <strong>{{ $customer['name'] }}</strong><br>
        @foreach($customer['address'] as $line){{ $line }}<br>@endforeach
        @if($customer['email']){{ $customer['email'] }}@endif
    </div>

    <div class="text-sm" style="margin-top: 16px;">{{ __('demand.salutation') }}</div>

    <div class="text-sm" style="margin-top: 10px; font-weight: bold; text-decoration: underline;">
        {{ __('demand.subject', ['amount' => $amount]) }}
    </div>

    <p class="text-sm" style="margin-top: 10px; text-align: justify;">
        {{ __('demand.intro', ['company' => $company['name'], 'amount' => $amount]) }}
    </p>

    <table class="items-table" style="margin-top: 6px;">
        <thead>
            <tr>
                <th>{{ __('demand.invoice_no') }}</th>
                <th>{{ __('demand.invoice_date') }}</th>
                <th>{{ __('demand.due_date') }}</th>
                <th class="text-right">{{ __('demand.outstanding') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach($letter->invoices as $invoice)
                <tr>
                    <td>{{ $invoice['number'] }}</td>
                    <td>{{ $fmtDate($invoice['date']) }}</td>
                    <td>{{ $fmtDate($invoice['due_date']) }}</td>
                    <td class="text-right">{{ number_format((float) $invoice['outstanding'], 2) }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td colspan="3" class="text-right font-bold" style="border-top: 2px solid #1e293b;">{{ __('demand.total') }}</td>
                <td class="text-right font-bold" style="border-top: 2px solid #1e293b;">{{ $amount }}</td>
            </tr>
        </tfoot>
    </table>

    <p class="text-sm" style="margin-top: 12px; text-align: justify;">
        {{ __('demand.demand', ['amount' => $amount, 'days' => $d['deadline_days'], 'deadline' => $fmtDate($letter->deadline_on)]) }}
    </p>

    @if($d['interest'] ?? null)
        <p class="text-sm" style="text-align: justify;">
            {{ __('demand.interest', ['rate' => $d['interest']['rate'], 'basis' => $d['interest']['basis']]) }}
        </p>
    @endif

    <div class="text-sm" style="margin-top: 8px; page-break-inside: avoid;">
        @if(count($d['payment_accounts']))
            {{ __('demand.pay_to') }}
            @foreach($d['payment_accounts'] as $account)
                <div style="margin: 4px 0 0 16px;">
                    {{ __('demand.holder') }}: <strong>{{ $account['holder'] }}</strong><br>
                    {{ __('demand.bank') }}: {{ $account['bank_name'] }}<br>
                    {{ __('demand.account_no') }}: {{ $account['account_number'] }}
                </div>
            @endforeach
            <div style="margin-top: 4px;">{{ __('demand.pay_reference', ['number' => $letter->number]) }}</div>
        @else
            {{ __('demand.no_payment_details') }}
        @endif
    </div>

    <p class="text-sm" style="margin-top: 12px; text-align: justify;">{{ __('demand.legal') }}</p>
    <p class="text-sm" style="text-align: justify;">{{ __('demand.already_paid') }}</p>

    <div class="text-sm" style="margin-top: 20px; page-break-inside: avoid;">
        {{ __('demand.closing') }}<br>
        @if($d['signatory']['signature'] ?? null)
            <img src="{{ public_path('storage/' . $d['signatory']['signature']) }}" alt="" style="max-height: 55px; max-width: 180px; margin-top: 6px;"><br>
        @else
            <div style="height: 50px;"></div>
        @endif
        <div style="border-top: 1px solid #334155; width: 320px; padding-top: 4px;">
            <strong>{{ $d['signatory']['name'] }}</strong><br>
            @if($d['signatory']['title']){{ $d['signatory']['title'] }}<br>@endif
            {{ __('demand.on_behalf', ['company' => $company['name']]) }}
        </div>
    </div>
@endsection
