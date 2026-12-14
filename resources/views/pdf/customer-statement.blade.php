@extends('pdf.layouts.master')

{{--
    G3-02: Statement of Account. $s is CustomerStatementBuilder::build() output (live or a frozen
    snapshot). Rendered with the app locale set to the statement's language (CustomerStatementPdf).
--}}
@php
    $fmtDate = fn ($d) => $d ? \Carbon\Carbon::parse($d)->format('d/m/Y') : '-';
    $money = fn ($v) => number_format((float) $v, 2);
    $closing = (float) $s['summary']['closing'];
    $openItems = $s['format'] === \App\Models\CustomerStatement::FORMAT_OPEN_ITEMS;
    $primary = $tenant->settings['primary_color'] ?? '#475569';
@endphp

@section('title', __('statement.title').' - '.$s['customer']['name'])

@section('content')
    <table class="header-table">
        <tr>
            <td width="50%" style="vertical-align: middle;">
                @if($tenant->logo_path)
                    <img src="{{ public_path('storage/' . $tenant->logo_path) }}" alt="{{ $tenant->name }}" style="max-height: 60px; max-width: 200px;">
                @else
                    <h1 style="margin: 0; color: #1e293b; font-size: 22px;">{{ $tenant->name }}</h1>
                @endif
            </td>
            <td width="50%" style="text-align: right; vertical-align: middle;">
                <div class="font-bold text-primary" style="font-size: 18px;">{{ __('statement.title') }}</div>
                <div class="text-sm text-muted">{{ __('statement.period') }}: {{ __('statement.period_range', ['from' => $fmtDate($s['from']), 'to' => $fmtDate($s['to'])]) }}</div>
                <div class="text-sm text-muted">{{ __('statement.statement_date') }}: {{ $fmtDate($s['generated_at']) }}</div>
            </td>
        </tr>
    </table>

    <div class="info-bg">
        <table class="info-table">
            <tr>
                <td width="50%" style="vertical-align: top; padding-right: 20px;">
                    <div class="font-bold text-sm" style="margin-bottom: 2px;">{{ $tenant->name }}</div>
                    <div class="text-sm text-muted" style="line-height: 1.4;">
                        @if($tenant->address){!! nl2br(e($tenant->address)) !!}<br>@endif
                        @if($tenant->phone)Tel: {{ $tenant->phone }}<br>@endif
                        @if($tenant->email){{ $tenant->email }}@endif
                    </div>
                </td>
                <td width="50%" style="vertical-align: top; padding-left: 20px;">
                    <div class="text-xs uppercase font-bold text-muted mb-2">{{ __('statement.to') }}</div>
                    <div class="font-bold text-sm" style="margin-bottom: 2px;">{{ $s['customer']['name'] }}</div>
                    <div class="text-sm text-muted" style="line-height: 1.4;">
                        @foreach($s['customer']['address'] as $line){{ $line }}<br>@endforeach
                        @if($s['customer']['code']){{ __('statement.customer_code') }}: {{ $s['customer']['code'] }}@endif
                    </div>
                </td>
            </tr>
        </table>
    </div>

    {{-- Summary --}}
    <table class="items-table" style="margin-top: 16px;">
        <thead>
            <tr>
                <th class="text-right">{{ __('statement.opening_balance') }}</th>
                <th class="text-right">{{ __('statement.invoiced') }}</th>
                <th class="text-right">{{ __('statement.received') }}</th>
                <th class="text-right">{{ __('statement.credited') }}</th>
                <th class="text-right">{{ __('statement.closing_balance') }}</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td class="text-right">{{ $money($s['summary']['opening']) }}</td>
                <td class="text-right">{{ $money($s['summary']['invoiced']) }}</td>
                <td class="text-right">{{ $money($s['summary']['received']) }}</td>
                <td class="text-right">{{ $money($s['summary']['credited']) }}</td>
                <td class="text-right font-bold">{{ $money($closing) }}</td>
            </tr>
        </tbody>
    </table>

    @if($openItems)
        <table class="items-table" style="margin-top: 16px;">
            <thead>
                <tr>
                    <th>{{ __('statement.number') }}</th>
                    <th>{{ __('statement.date') }}</th>
                    <th>{{ __('statement.due_date') }}</th>
                    <th class="text-right">{{ __('statement.days_overdue') }}</th>
                    <th class="text-right">{{ __('statement.invoice_total') }}</th>
                    <th class="text-right">{{ __('statement.outstanding') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse($s['open_items'] as $item)
                    <tr>
                        <td>{{ $item['number'] }}</td>
                        <td>{{ $fmtDate($item['date']) }}</td>
                        <td>{{ $fmtDate($item['due_date']) }}</td>
                        <td class="text-right">{{ $item['days_overdue'] ?: '-' }}</td>
                        <td class="text-right">{{ $money($item['total']) }}</td>
                        <td class="text-right">{{ $money($item['outstanding']) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-center text-muted">{{ __('statement.no_open_items') }}</td></tr>
                @endforelse
                @if((float) $s['aging']['unapplied'] != 0)
                    <tr>
                        <td colspan="5" class="text-muted">{{ __('statement.unapplied') }}</td>
                        <td class="text-right">{{ $money($s['aging']['unapplied']) }}</td>
                    </tr>
                @endif
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="5" class="text-right font-bold" style="border-top: 2px solid {{ $primary }};">{{ __('statement.amount_due') }} ({{ __('statement.as_at', ['date' => $fmtDate($s['to'])]) }})</td>
                    <td class="text-right font-bold" style="border-top: 2px solid {{ $primary }};">{{ $money($closing) }}</td>
                </tr>
            </tfoot>
        </table>
    @else
        <table class="items-table" style="margin-top: 16px;">
            <thead>
                <tr>
                    <th width="12%">{{ __('statement.date') }}</th>
                    <th width="14%">{{ __('statement.type') }}</th>
                    <th width="18%">{{ __('statement.number') }}</th>
                    <th width="14%">{{ __('statement.reference') }}</th>
                    <th width="14%" class="text-right">{{ __('statement.debit') }}</th>
                    <th width="14%" class="text-right">{{ __('statement.credit') }}</th>
                    <th width="14%" class="text-right">{{ __('statement.balance') }}</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>{{ $fmtDate($s['from']) }}</td>
                    <td colspan="5" class="text-muted">{{ __('statement.brought_forward') }}</td>
                    <td class="text-right">{{ $money($s['summary']['opening']) }}</td>
                </tr>
                @forelse($s['lines'] as $line)
                    <tr>
                        <td>{{ $fmtDate($line['date']) }}</td>
                        <td>{{ __('statement.type_'.$line['type']) }}</td>
                        <td>{{ $line['number'] }}</td>
                        <td class="text-muted" style="white-space: nowrap;">{{ $line['type'] === 'invoice' && $line['due_date'] ? __('statement.due_on', ['date' => $fmtDate($line['due_date'])]) : ($line['reference'] ?? '') }}</td>
                        <td class="text-right">{{ $line['debit'] ? $money($line['debit']) : '' }}</td>
                        <td class="text-right">{{ $line['credit'] ? $money($line['credit']) : '' }}</td>
                        <td class="text-right">{{ $money($line['balance']) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-center text-muted">{{ __('statement.no_activity') }}</td></tr>
                @endforelse
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="6" class="text-right font-bold" style="border-top: 2px solid {{ $primary }};">{{ __('statement.closing_balance') }} ({{ __('statement.as_at', ['date' => $fmtDate($s['to'])]) }})</td>
                    <td class="text-right font-bold" style="border-top: 2px solid {{ $primary }};">{{ $money($closing) }}</td>
                </tr>
            </tfoot>
        </table>
    @endif

    {{-- Aging as at the statement date --}}
    <div style="margin-top: 16px; page-break-inside: avoid;">
        <div class="text-xs uppercase font-bold text-muted mb-2">{{ __('statement.aging') }} ({{ __('statement.as_at', ['date' => $fmtDate($s['to'])]) }})</div>
        <table class="items-table" style="margin-top: 0;">
            <thead>
                <tr>
                    @foreach(\App\Services\Sales\CustomerLedger::BUCKETS as $bucket)
                        <th class="text-right">{{ __('statement.bucket_'.$bucket) }}</th>
                    @endforeach
                    @if((float) $s['aging']['unapplied'] != 0)
                        <th class="text-right">{{ __('statement.unapplied') }}</th>
                    @endif
                    <th class="text-right">{{ __('statement.total') }}</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    @foreach(\App\Services\Sales\CustomerLedger::BUCKETS as $bucket)
                        <td class="text-right">{{ $money($s['aging']['buckets'][$bucket] ?? 0) }}</td>
                    @endforeach
                    @if((float) $s['aging']['unapplied'] != 0)
                        <td class="text-right">{{ $money($s['aging']['unapplied']) }}</td>
                    @endif
                    <td class="text-right font-bold">{{ $money($s['aging']['total']) }}</td>
                </tr>
            </tbody>
        </table>
    </div>

    <div style="margin-top: 24px; page-break-inside: avoid;">
        @if($closing > 0)
            <div class="text-xs uppercase font-bold text-primary mb-2">{{ __('statement.payment_details') }}</div>
            <div class="text-sm text-muted">
                @if($paymentAccounts->isNotEmpty())
                    {{ __('statement.pay_to') }}
                    @foreach($paymentAccounts as $account)
                        <div style="margin-top: 4px;">
                            <strong>{{ $account->account_holder_name ?: $tenant->name }}</strong><br>
                            {{ __('statement.bank') }}: {{ $account->bank_name }}<br>
                            {{ __('statement.account_no') }}: {{ $account->account_number }}
                        </div>
                    @endforeach
                    <div style="margin-top: 4px;">{{ __('statement.reference_hint') }}</div>
                @else
                    {{ __('statement.no_payment_details', ['company' => $tenant->name]) }}
                @endif
            </div>
        @elseif($closing < 0)
            <div class="text-sm text-muted">{{ __('statement.credit_balance') }}</div>
        @endif

        <div class="text-sm" style="margin-top: 16px;">{{ __('statement.discrepancy') }}</div>
        <div class="text-xs text-muted" style="margin-top: 4px;">{{ __('statement.computer_generated') }}</div>
    </div>
@endsection
