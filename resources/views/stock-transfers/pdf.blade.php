<!DOCTYPE html>
<html>
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
    <title>Stock Transfer {{ $transfer->transfer_number }}</title>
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
            border-bottom: 2px solid #00b4a0;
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
            background: #00b4a0;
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
            color: #00b4a0;
            margin-bottom: 4px;
        }
        .company-info {
            font-size: 10px;
            color: #64748b;
            line-height: 1.5;
        }
        .transfer-title {
            font-size: 24px;
            font-weight: bold;
            color: #1e293b;
            text-align: right;
        }
        .transfer-no {
            font-size: 14px;
            color: #00b4a0;
            text-align: right;
            margin-top: 4px;
        }
        .transfer-meta {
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
        .status-in_transit { background: #dbeafe; color: #1e40af; }
        .status-completed { background: #dcfce7; color: #166534; }
        .status-partially_received { background: #fef3c7; color: #92400e; }
        .status-cancelled { background: #fee2e2; color: #991b1b; }
        .locations-section {
            width: 100%;
            margin-bottom: 25px;
        }
        .locations-table {
            width: 100%;
        }
        .locations-table td {
            vertical-align: top;
            width: 50%;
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
        .transfer-details {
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
            border-top: 2px solid #00b4a0;
            padding-top: 10px;
            margin-top: 5px;
            font-size: 14px;
            font-weight: bold;
            color: #00b4a0;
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
        $fmt = function ($value) use ($currencyCode, $precision) {
            $formatted = number_format((float) $value, (int) $precision, '.', ',');
            return $currencyCode ? $currencyCode . ' ' . $formatted : $formatted;
        };
        $fmtNum = function ($value) use ($precision) {
            return number_format((float) $value, (int) $precision, '.', ',');
        };
        $statusClass = 'status-' . strtolower(str_replace('_', '_', $transfer->status));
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
                    <div class="transfer-title">{{ __('STOCK TRANSFER') }}</div>
                    <div class="transfer-no">{{ $transfer->transfer_number }}</div>
                    <div class="transfer-meta">
                        Dispatch Date: {{ $transfer->dispatch_date?->format($dateFormat) }}<br>
                        @if($transfer->received_date)
                            Received Date: {{ $transfer->received_date?->format($dateFormat) }}<br>
                        @endif
                        Status: <span class="status-badge {{ $statusClass }}">{{ str_replace('_', ' ', $transfer->status) }}</span>
                    </div>
                </td>
            </tr>
        </table>
    </div>

    <div class="locations-section">
        <table class="locations-table">
            <tr>
                <td>
                    <div class="section-label">{{ __('From (Source Location)') }}</div>
                    @if($sourceLocation)
                        @php $src = is_object($sourceLocation) ? $sourceLocation : (object) $sourceLocation; @endphp
                        <div class="branch-name">{{ $src->name }}</div>
                        <div class="branch-info">
                            @if($src->code)Code: {{ $src->code }}<br>@endif
                            @if($src->phone)Phone: {{ $src->phone }}<br>@endif
                            @if($src->address){{ $src->address }}<br>@endif
                            {{ $src->city ?? '' }}{{ ($src->city ?? '') && ($src->state ?? '') ? ', ' : '' }}{{ $src->state ?? '' }}
                        </div>
                    @endif
                </td>
                <td style="text-align: right;">
                    <div class="section-label">{{ __('To (Destination Location)') }}</div>
                    @if($destinationLocation)
                        @php $dst = is_object($destinationLocation) ? $destinationLocation : (object) $destinationLocation; @endphp
                        <div class="branch-name">{{ $dst->name }}</div>
                        <div class="branch-info">
                            @if($dst->code)Code: {{ $dst->code }}<br>@endif
                            @if($dst->phone)Phone: {{ $dst->phone }}<br>@endif
                            @if($dst->address){{ $dst->address }}<br>@endif
                            {{ $dst->city ?? '' }}{{ ($dst->city ?? '') && ($dst->state ?? '') ? ', ' : '' }}{{ $dst->state ?? '' }}
                        </div>
                    @endif
                </td>
            </tr>
        </table>
    </div>

    <div class="transfer-details">
        <table class="details-table">
            <tr>
                <td class="label">Carrier / Driver:</td>
                <td class="value">{{ $transfer->carrier_name ?? 'N/A' }}</td>
                <td class="label">Reference / Waybill #:</td>
                <td class="value">{{ $transfer->reference_no ?? 'N/A' }}</td>
            </tr>
            <tr>
                <td class="label">Dispatched By:</td>
                <td class="value">{{ $transfer->creator?->name ?? 'System' }}</td>
                <td class="label">Received By:</td>
                <td class="value">{{ $transfer->receiver?->name ?? 'Pending' }}</td>
            </tr>
        </table>
    </div>

    <table class="items-table">
        <thead>
            <tr>
                <th style="width: 5%;">#</th>
                <th style="width: 28%;">{{ __('Product') }}</th>
                <th style="width: 15%;">Batch #</th>
                <th style="width: 12%;" class="center">{{ __('Expiry') }}</th>
                <th style="width: 12%;" class="right">{{ __('Qty Transferred') }}</th>
                <th style="width: 12%;" class="right">{{ __('Qty Received') }}</th>
                <th style="width: 8%;" class="right">{{ __('Unit Cost') }}</th>
                <th style="width: 13%;" class="right">{{ __('Total Value') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach($transfer->items as $index => $item)
                <tr>
                    <td>{{ $index + 1 }}</td>
                    <td>
                        {{ $item->product?->name ?? 'N/A' }}
                        @if($item->product?->sku)
                            <br><span style="font-size: 9px; color: #94a3b8;">SKU: {{ $item->product->sku }}</span>
                        @endif
                    </td>
                    <td>{{ $item->batch_number ?? ($item->sourceBatch?->batch_number ?? 'N/A') }}</td>
                    <td class="center">{{ $item->expiry_date?->format($dateFormat) ?? 'N/A' }}</td>
                    <td class="right">{{ $fmtNum($item->quantity_transferred) }}</td>
                    <td class="right">{{ $item->quantity_received !== null ? $fmtNum($item->quantity_received) : '—' }}</td>
                    <td class="right">{{ $fmt($item->unit_cost) }}</td>
                    <td class="right" style="font-weight: 600;">{{ $fmt($item->total_value) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="totals-section">
        <table class="totals-table">
            <tr>
                <td class="label">{{ __('Total Items') }}</td>
                <td class="value">{{ $transfer->total_items }}</td>
            </tr>
            <tr>
                <td class="label">{{ __('Total Quantity') }}</td>
                <td class="value">{{ $fmtNum($transfer->total_quantity) }}</td>
            </tr>
            <tr class="grand-total">
                <td class="label">{{ __('Total Transfer Value') }}</td>
                <td class="value">{{ $fmt($transfer->total_value) }}</td>
            </tr>
        </table>
    </div>

    @if($transfer->notes)
    <div class="notes-section">
        <h4>{{ __('Notes') }}</h4>
        <p>{{ $transfer->notes }}</p>
    </div>
    @endif

    <div class="signature-section">
        <table class="signature-table">
            <tr>
                <td>
                    <div class="signature-line">{{ __('Dispatched By (Signature)') }}</div>
                </td>
                <td>
                    <div class="signature-line">{{ __('Received By (Signature)') }}</div>
                </td>
            </tr>
        </table>
    </div>

    <div class="footer">
        <p>This document authorizes the transfer of inventory between company locations. Stock is deducted from source and deposited at destination upon receipt.</p>
        <p style="margin-top: 4px;">Generated on {{ now($timezone)->format($dateFormat . ' H:i') }}</p>
    </div>
</body>
</html>
