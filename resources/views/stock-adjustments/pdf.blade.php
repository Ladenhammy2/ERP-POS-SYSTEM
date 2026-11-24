<!DOCTYPE html>
<html>
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
    <title>Stock Adjustment {{ $adjustment->reference_no }}</title>
    <style>
        @page {
            margin: 0;
        }
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        body {
            font-family: 'DejaVu Sans', Arial, sans-serif;
            font-size: 11px;
            color: #1e293b;
            background: #fff;
            padding: 40px;
        }
        .header {
            width: 100%;
            margin-bottom: 30px;
            border-bottom: 2px solid #6366f1;
            padding-bottom: 20px;
        }
        .header-table {
            width: 100%;
        }
        .header-table td {
            vertical-align: top;
        }
        .logo {
            width: 80px;
            height: auto;
        }
        .logo-placeholder {
            width: 80px;
            height: 80px;
            background: #6366f1;
            color: #fff;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
            font-weight: bold;
            border-radius: 8px;
        }
        .company-name {
            font-size: 20px;
            font-weight: bold;
            color: #6366f1;
            margin-bottom: 4px;
        }
        .company-info {
            font-size: 10px;
            color: #64748b;
            line-height: 1.5;
        }
        .adjustment-title {
            font-size: 24px;
            font-weight: bold;
            color: #1e293b;
            text-align: right;
        }
        .adjustment-no {
            font-size: 14px;
            color: #6366f1;
            text-align: right;
            margin-top: 4px;
        }
        .adjustment-meta {
            font-size: 10px;
            color: #64748b;
            text-align: right;
            margin-top: 8px;
            line-height: 1.6;
        }
        .status-badge {
            display: inline-block;
            padding: 3px 10px;
            border-radius: 12px;
            font-size: 10px;
            font-weight: bold;
            text-transform: uppercase;
        }
        .status-draft { background: #f1f5f9; color: #475569; }
        .status-posted { background: #dcfce7; color: #166534; }
        .status-cancelled { background: #fee2e2; color: #991b1b; }
        .location-section {
            width: 100%;
            margin-bottom: 25px;
        }
        .section-label {
            font-size: 10px;
            font-weight: bold;
            text-transform: uppercase;
            color: #94a3b8;
            margin-bottom: 6px;
            letter-spacing: 0.5px;
        }
        .branch-name {
            font-size: 13px;
            font-weight: bold;
            color: #1e293b;
            margin-bottom: 4px;
        }
        .branch-info {
            font-size: 10px;
            color: #64748b;
            line-height: 1.5;
        }
        .details-section {
            width: 100%;
            margin-bottom: 25px;
        }
        .details-table {
            width: 100%;
            border-collapse: collapse;
        }
        .details-table td {
            padding: 5px 0;
            font-size: 11px;
            color: #475569;
        }
        .details-table td.label {
            width: 25%;
            font-weight: 600;
            color: #64748b;
        }
        .details-table td.value {
            width: 25%;
            color: #1e293b;
        }
        .items-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 25px;
        }
        .items-table th {
            background: #f1f5f9;
            color: #475569;
            font-size: 10px;
            font-weight: bold;
            text-transform: uppercase;
            padding: 10px 8px;
            text-align: left;
            border-bottom: 2px solid #e2e8f0;
        }
        .items-table th.right { text-align: right; }
        .items-table th.center { text-align: center; }
        .items-table td {
            padding: 8px;
            font-size: 11px;
            border-bottom: 1px solid #e2e8f0;
            color: #334155;
        }
        .items-table td.right { text-align: right; }
        .items-table td.center { text-align: center; }
        .items-table tr:last-child td {
            border-bottom: none;
        }
        .direction-add { color: #166534; font-weight: bold; }
        .direction-subtract { color: #991b1b; font-weight: bold; }
        .totals-section {
            width: 100%;
            margin-bottom: 20px;
        }
        .totals-table {
            width: 320px;
            margin-left: auto;
            border-collapse: collapse;
        }
        .totals-table td {
            padding: 6px 0;
            font-size: 11px;
            color: #475569;
        }
        .totals-table td.label {
            text-align: left;
        }
        .totals-table td.value {
            text-align: right;
            font-weight: 600;
        }
        .totals-table tr.grand-total td {
            border-top: 2px solid #6366f1;
            padding-top: 10px;
            margin-top: 5px;
            font-size: 14px;
            font-weight: bold;
            color: #6366f1;
        }
        .notes-section {
            margin-top: 20px;
            padding: 12px;
            background: #fffbeb;
            border-left: 3px solid #f59e0b;
            border-radius: 4px;
        }
        .notes-section h4 {
            font-size: 10px;
            font-weight: bold;
            color: #92400e;
            margin-bottom: 4px;
        }
        .notes-section p {
            font-size: 10px;
            color: #78350f;
            line-height: 1.5;
        }
        .footer {
            margin-top: 40px;
            padding-top: 20px;
            border-top: 1px solid #e2e8f0;
            text-align: center;
            font-size: 9px;
            color: #94a3b8;
        }
        .signature-section {
            width: 100%;
            margin-top: 50px;
        }
        .signature-table {
            width: 100%;
        }
        .signature-table td {
            width: 50%;
            text-align: center;
            font-size: 10px;
            color: #64748b;
        }
        .signature-line {
            border-top: 1px solid #94a3b8;
            margin-top: 40px;
            padding-top: 6px;
        }
    </style>
</head>
<body>
    @php
        $dateFormat = $company?->date_format ?: 'd/m/Y';
        $timezone = $company?->timezone ?: config('app.timezone', 'UTC');
        $currencyCode = $currencyCode ?? ($company?->default_currency_code ?: '');
        $precision = $precision ?? ($company?->default_currency_precision ?? 2);
        $fmtNum = function ($value) use ($precision) {
            return number_format((float) $value, (int) $precision, '.', ',');
        };
        $statusClass = 'status-' . strtolower($adjustment->status);
        $reasonLabels = [
            'DAMAGED' => 'Damaged',
            'EXPIRED' => 'Expired',
            'FOUND' => 'Found Stock',
            'SHRINKAGE' => 'Shrinkage/Theft',
            'INTERNAL_USE' => 'Internal Use',
            'CORRECTION' => 'Data Entry Correction',
        ];
    @endphp

    <div class="header">
        <table class="header-table">
            <tr>
                <td style="width: 60%;">
                    @if($logoBase64)
                        <img src="data:{{ $logoMime ?? 'image/png' }};base64,{{ $logoBase64 }}" alt="Company Logo" class="logo">
                    @else
                        <div class="logo-placeholder">{{ __('LOGO') }}</div>
                    @endif
                    <div style="margin-top: 12px;">
                        <div class="company-name">{{ $company?->name ?? 'Company' }}</div>
                        @if($company)
                            <div class="company-info">
                                {{ $company->address ?? '' }}<br>
                                {{ $company->city ?? '' }}{{ $company->city && $company->state ? ', ' : '' }}{{ $company->state ?? '' }}
                                @if($company->phone)<br>Phone: {{ $company->phone }}@endif
                                @if($company->email)<br>Email: {{ $company->email }}@endif
                            </div>
                        @endif
                    </div>
                </td>
                <td style="width: 40%; text-align: right;">
                    <div class="adjustment-title">{{ __('STOCK ADJUSTMENT') }}</div>
                    <div class="adjustment-no">{{ $adjustment->reference_no }}</div>
                    <div class="adjustment-meta">
                        Adjustment Date: {{ $adjustment->adjustment_date?->format($dateFormat) }}<br>
                        Status: <span class="status-badge {{ $statusClass }}">{{ $adjustment->status }}</span>
                    </div>
                </td>
            </tr>
        </table>
    </div>

    <div class="location-section">
        <div class="section-label">{{ __('Branch / Location') }}</div>
        @if($location)
            @php $loc = is_object($location) ? $location : (object) $location; @endphp
            <div class="branch-name">{{ $loc->name }}</div>
            <div class="branch-info">
                @if($loc->code)Code: {{ $loc->code }}<br>@endif
                @if($loc->phone)Phone: {{ $loc->phone }}<br>@endif
                @if($loc->address){{ $loc->address }}<br>@endif
                {{ $loc->city ?? '' }}{{ ($loc->city ?? '') && ($loc->state ?? '') ? ', ' : '' }}{{ $loc->state ?? '' }}
            </div>
        @endif
    </div>

    <div class="details-section">
        <table class="details-table">
            <tr>
                <td class="label">Reference #:</td>
                <td class="value">{{ $adjustment->reference_no }}</td>
                <td class="label">Adjustment Date:</td>
                <td class="value">{{ $adjustment->adjustment_date?->format($dateFormat) }}</td>
            </tr>
            <tr>
                <td class="label">Created By:</td>
                <td class="value">{{ $adjustment->creator?->name ?? 'System' }}</td>
                <td class="label">Total Items:</td>
                <td class="value">{{ $adjustment->total_items }}</td>
            </tr>
        </table>
    </div>

    <table class="items-table">
        <thead>
            <tr>
                <th style="width: 5%;">#</th>
                <th style="width: 21%;">{{ __('Product') }}</th>
                <th style="width: 10%;">Batch #</th>
                <th style="width: 9%;" class="center">{{ __('Direction') }}</th>
                <th style="width: 9%;" class="right">{{ __('Current Qty') }}</th>
                <th style="width: 8%;" class="right">{{ __('Adj Qty') }}</th>
                <th style="width: 9%;" class="right">{{ __('New Qty') }}</th>
                <th style="width: 10%;" class="right">{{ __('Unit Cost') }}</th>
                <th style="width: 10%;" class="right">{{ __('Value') }}</th>
                <th style="width: 9%;">{{ __('Reason') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach($adjustment->items as $index => $item)
                <tr>
                    <td>{{ $index + 1 }}</td>
                    <td>
                        {{ $item->product?->name ?? 'N/A' }}
                        @if($item->product?->sku)
                            <br><span style="font-size: 9px; color: #94a3b8;">SKU: {{ $item->product->sku }}</span>
                        @endif
                    </td>
                    <td>{{ $item->batch?->batch_number ?? 'N/A' }}</td>
                    <td class="center">
                        @if($item->direction === 'ADD')
                            <span class="direction-add">ADD</span>
                        @else
                            <span class="direction-subtract">SUB</span>
                        @endif
                    </td>
                    <td class="right">{{ $fmtNum($item->current_quantity) }}</td>
                    <td class="right">{{ $fmtNum($item->adjusted_quantity) }}</td>
                    <td class="right" style="font-weight: 600;">{{ $fmtNum($item->new_quantity) }}</td>
                    <td class="right">{{ $currencyCode }} {{ $fmtNum($item->unit_cost) }}</td>
                    <td class="right" style="font-weight: 600;">{{ $currencyCode }} {{ $fmtNum($item->line_value) }}</td>
                    <td>{{ $reasonLabels[$item->reason] ?? $item->reason }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="totals-section">
        <table class="totals-table">
            <tr>
                <td class="label">{{ __('Total Line Items') }}</td>
                <td class="value">{{ $adjustment->total_items }}</td>
            </tr>
            <tr>
                <td class="label">{{ __('Net Stock Adjustment') }}</td>
                <td class="value">{{ ($adjustment->net_quantity >= 0 ? '+' : '') . $fmtNum($adjustment->net_quantity) }} units</td>
            </tr>
            <tr>
                <td class="label">{{ __('Value Added') }}</td>
                <td class="value">{{ $currencyCode }} {{ $fmtNum($adjustment->value_added) }}</td>
            </tr>
            <tr>
                <td class="label">{{ __('Value Written Off') }}</td>
                <td class="value">{{ $currencyCode }} {{ $fmtNum($adjustment->value_written_off) }}</td>
            </tr>
            <tr class="grand-total">
                <td class="label">{{ __('Net Adjustment Value') }}</td>
                <td class="value">{{ $currencyCode }} {{ ($adjustment->net_value >= 0 ? '+' : '-') . $fmtNum(abs($adjustment->net_value)) }}</td>
            </tr>
        </table>
    </div>

    @if($adjustment->notes)
    <div class="notes-section">
        <h4>{{ __('Audit Notes') }}</h4>
        <p>{{ $adjustment->notes }}</p>
    </div>
    @endif

    <div class="signature-section">
        <table class="signature-table">
            <tr>
                <td>
                    <div class="signature-line">{{ __('Prepared By (Signature)') }}</div>
                </td>
                <td>
                    <div class="signature-line">{{ __('Approved By (Signature)') }}</div>
                </td>
            </tr>
        </table>
    </div>

    <div class="footer">
        <p>This document records a stock adjustment for inventory reconciliation purposes.</p>
        <p style="margin-top: 4px;">Generated on {{ now($timezone)->format($dateFormat . ' H:i') }}</p>
    </div>
</body>
</html>
