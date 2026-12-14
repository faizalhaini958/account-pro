@extends('pdf.layouts.master')

@section('title', __('documents.invoice').' '.$invoice->number)

@section('content')
    {{-- Header Section: Logo & Document Info --}}
    <table class="header-table">
        <tr>
            <td width="50%" style="vertical-align: middle;">
                <div class="logo">
                     @if(isset($tenant) && $tenant && $tenant->logo_path)
                        <img src="{{ public_path('storage/' . $tenant->logo_path) }}" alt="{{ $tenant->name }}" style="max-height: 60px; max-width: 200px;">
                    @else
                        <h1 style="margin: 0; color: #1e293b; font-size: 24px;">{{ $tenant->name ?? config('app.name') }}</h1>
                    @endif
                </div>
            </td>
            <td width="50%" style="text-align: right; vertical-align: middle;">
                <table width="100%">
                    <tr>
                        <td class="text-right text-muted uppercase text-xs">{{ __('documents.date') }}</td>
                        <td class="text-right text-muted uppercase text-xs" style="padding-left: 20px;">{{ __('documents.invoice_no') }}</td>
                    </tr>
                    <tr>
                        <td class="text-right font-bold" style="font-size: 14px;">{{ $invoice->date->locale(app()->getLocale())->translatedFormat('d F Y') }}</td>
                        <td class="text-right font-bold text-primary" style="font-size: 14px;">{{ $invoice->number }}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    {{-- Supplier & Customer Info Block (Grey Background) --}}
    <div class="info-bg">
        <table class="info-table">
            <tr>
                <td width="50%" style="vertical-align: top; padding-right: 20px;">
                    <div class="text-xs uppercase font-bold text-muted mb-2">{{ __('documents.supplier') }}</div>
                    <div class="font-bold text-sm" style="margin-bottom: 2px;">{{ $tenant->name ?? config('app.name') }}</div>

                    <div class="text-sm text-muted" style="line-height: 1.4;">
                         @if($tenant->address)
                            {!! nl2br(e($tenant->address)) !!}<br>
                        @endif
                        @if($tenant->sst_number)
                            SST: {{ $tenant->sst_number }}<br>
                        @endif
                         @if($tenant->tin)
                            TIN: {{ $tenant->tin }}
                        @endif
                    </div>
                </td>
                <td width="50%" style="vertical-align: top; text-align: right; padding-left: 20px;">
                    <div class="text-xs uppercase font-bold text-muted mb-2">{{ __('documents.customer') }}</div>
                    <div class="font-bold text-sm" style="margin-bottom: 2px;">{{ $invoice->customer->name }}</div>
                     <div class="text-sm text-muted" style="line-height: 1.4;">
                         @if($invoice->customer->address)
                            {!! nl2br(e($invoice->customer->address)) !!}<br>
                        @endif
                        @if($invoice->customer->phone)
                            {{ $invoice->customer->phone }}<br>
                        @endif
                        @if($invoice->customer->email)
                            {{ $invoice->customer->email }}
                        @endif
                    </div>
                </td>
            </tr>
        </table>
    </div>

    {{-- Items Table --}}
    <table class="items-table">
        <thead>
            <tr>
                <th width="5%" class="text-center">#</th>
                <th width="40%">{{ __('documents.product_details') }}</th>
                <th width="15%" class="text-right">{{ __('documents.price') }}</th>
                <th width="10%" class="text-right">{{ __('documents.qty') }}</th>
                <th width="10%" class="text-center">{{ __('documents.tax') }}</th>
                <th width="20%" class="text-right">{{ __('documents.subtotal') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach($invoice->items as $index => $item)
            <tr>
                <td class="text-center text-muted">{{ $index + 1 }}.</td>
                <td>
                    <div class="font-bold">{{ $item->description }}</div>
                    {{-- Optional: Description details if any --}}
                </td>
                <td class="text-right">{{ number_format($item->unit_price, 2) }}</td>
                <td class="text-right">{{ $item->quantity }}</td>
                <td class="text-center">{{ $item->tax_percent > 0 ? $item->tax_percent . '%' : '-' }}</td>
                <td class="text-right">{{ number_format($item->total, 2) }}</td>
            </tr>
            @endforeach
        </tbody>

        {{-- Table Footer for Layout Spacing if needed --}}
        <tfoot>
            <tr>
                <td colspan="6" style="border-bottom: 2px solid {{ $tenant->settings['primary_color'] ?? '#475569' }};"></td>
            </tr>
        </tfoot>
    </table>

    {{-- Totals Block --}}
    <div class="totals-block">
        <table width="100%">
            <tr>
                 <td class="text-right text-muted total-line">{{ __('documents.net_total') }}:</td>
                 <td class="text-right total-line font-bold" style="color: {{ $tenant->settings['primary_color'] ?? '#475569' }};">{{ number_format($invoice->subtotal, 2) }}</td>
            </tr>
            <tr>
                 <td class="text-right text-muted total-line">{{ __('documents.tax') }}:</td>
                 <td class="text-right total-line font-bold" style="color: {{ $tenant->settings['primary_color'] ?? '#475569' }};">{{ number_format($invoice->tax_amount, 2) }}</td>
            </tr>
        </table>

        <div class="grand-total-box">
            <table width="100%">
                 <tr>
                    <td class="text-left" style="color: white;">{{ __('documents.total') }}:</td>
                    <td class="text-right" style="color: white; font-size: 16px;">{{ number_format($invoice->total, 2) }}</td>
                </tr>
            </table>
        </div>

        {{-- G0-03: what is still owed (after receipts and credit notes). --}}
        @if(in_array($invoice->status, ['posted', 'partial', 'paid'], true))
            <table width="100%" style="margin-top: 6px;">
                @if((float) $invoice->paid_amount + (float) $invoice->credited_amount > 0)
                    <tr>
                        <td class="text-right text-muted total-line">{{ __('documents.paid') }}:</td>
                        <td class="text-right total-line">{{ number_format((float) $invoice->paid_amount + (float) $invoice->credited_amount, 2) }}</td>
                    </tr>
                @endif
                <tr>
                    <td class="text-right total-line font-bold">{{ __('documents.amount_due') }}:</td>
                    <td class="text-right total-line font-bold">{{ number_format((float) $invoice->outstanding_amount, 2) }}</td>
                </tr>
                @if($invoice->due_date)
                    <tr>
                        <td class="text-right text-muted total-line">{{ __('documents.due_date') }}:</td>
                        <td class="text-right total-line">{{ $invoice->due_date->format('d/m/Y') }}</td>
                    </tr>
                @endif
            </table>
        @endif
    </div>

    <div class="clear"></div>

    {{-- Payment Details & Notes --}}
    <div style="margin-top: 40px; width: 55%;">
        @if(!empty($qrCode) && ($invoice->include_qr_code ?? true))
            <div style="float: right; margin-left: 20px; text-align: center;">
                <img src="{{ $qrCode }}" alt="{{ __('documents.einvoice_qr') }}" style="width: 80px; height: 80px; border: 1px solid #e2e8f0; padding: 5px;">
                <div style="font-size: 8px; color: #64748b;">{{ __('documents.einvoice_qr') }}</div>
            </div>
        @endif

        @include('pdf.partials.payment-details', [
            'tenantId' => $invoice->tenant_id,
            'holderName' => $tenant->name ?? $invoice->tenant?->name ?? '',
            'amountDue' => (float) $invoice->outstanding_amount,
            'reference' => $invoice->number,
            'payUrl' => $payUrl ?? null,
        ])

        @if($invoice->notes)
        <div>
            <div class="text-xs uppercase font-bold text-primary mb-2">{{ __('documents.notes') }}</div>
            <div class="text-sm text-muted italic">
                {!! nl2br(e($invoice->notes)) !!}
            </div>
        </div>
        @endif

         {{-- Validation Info --}}
        @if(isset($eInvoiceDocument) && $eInvoiceDocument->uuid)
             <div style="margin-top: 20px; font-size: 10px; color: #16a34a;">
                {{ __('documents.lhdn_validated') }}: {{ Str::limit($eInvoiceDocument->uuid, 30) }}
            </div>
        @endif
    </div>

    {{-- Signature Section --}}
    <div style="margin-top: 40px; text-align: right; clear: both;">
        @if($invoice->signature_type && $invoice->signature_type !== 'none')
            <div style="display: inline-block; text-align: center;">
                <div style="border-bottom: 1px solid #e5e7eb; padding-bottom: 10px; margin-bottom: 5px;">
                    @if($tenant && $tenant->signature_path)
                        <img src="{{ public_path('storage/' . $tenant->signature_path) }}" alt="Signature" style="max-height: 60px; max-width: 200px;">
                    @endif
                </div>
                @if($invoice->signature_name)
                    <div class="font-bold text-sm">{{ $invoice->signature_name }}</div>
                @endif
                <div class="text-xs text-muted">{{ __('documents.authorized_signatory') }}</div>
            </div>
        @else
            <div style="display: inline-block; text-align: center; padding: 20px; border: 1px dashed #e5e7eb; background-color: #f9fafb;">
                <div class="text-sm text-muted" style="font-style: italic;">
                    {{ __('documents.computer_generated') }}<br>
                    {{ __('documents.no_signature') }}
                </div>
            </div>
        @endif
    </div>
@endsection
