<!DOCTYPE html>
<html>
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
    <title>Proforma {{ $proforma->proforma_number }}</title>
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
        .proforma-title {
            font-size: 24px;
            font-weight: bold;
            color: #1e293b;
            text-align: right;
        }
        .proforma-no {
            font-size: 14px;
            color: #6366f1;
            text-align: right;
            margin-top: 4px;
        }
        .proforma-meta {
            font-size: 10px;
            color: #64748b;
            text-align: right;
            margin-top: 8px;
            line-height: 1.6;
        }
        .validity-banner {
            background: #e0e7ff;
            border: 1px solid #6366f1;
            border-radius: 6px;
            padding: 8px 14px;
            margin-bottom: 20px;
            font-size: 11px;
            color: #3730a3;
            text-align: center;
            font-weight: 600;
        }
        .billing-section {
            width: 100%;
            margin-bottom: 25px;
        }
        .billing-table {
            width: 100%;
        }
        .billing-table td {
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
        .customer-name {
            font-size: 13px;
            font-weight: bold;
            color: #1e293b;
            margin-bottom: 4px;
        }
        .customer-info {
            font-size: 10px;
            color: #64748b;
            line-height: 1.5;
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
        .items-table th.right {
            text-align: right;
        }
        .items-table th.center {
            text-align: center;
        }
        .items-table td {
            padding: 8px;
            font-size: 11px;
            border-bottom: 1px solid #e2e8f0;
            color: #334155;
        }
        .items-table td.right {
            text-align: right;
        }
        .items-table td.center {
            text-align: center;
        }
        .items-table tr:last-child td {
            border-bottom: none;
        }
        .stock-badge {
            display: inline-block;
            padding: 2px 8px;
            border-radius: 10px;
            font-size: 9px;
            font-weight: bold;
            text-transform: uppercase;
        }
        .stock-in {
            background: #dcfce7;
            color: #166534;
        }
        .stock-out {
            background: #fee2e2;
            color: #991b1b;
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
            border-top: 2px solid #6366f1;
            padding-top: 10px;
            margin-top: 5px;
            font-size: 14px;
            font-weight: bold;
            color: #6366f1;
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
        .status-sent { background: #dbeafe; color: #1e40af; }
        .status-accepted { background: #dcfce7; color: #166534; }
        .status-rejected { background: #fee2e2; color: #991b1b; }
        .status-expired { background: #fef3c7; color: #92400e; }
        .status-converted { background: #e0e7ff; color: #3730a3; }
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
        .terms-section {
            margin-top: 15px;
            padding: 12px;
            background: #f0f9ff;
            border-left: 3px solid #6366f1;
            border-radius: 4px;
        }
        .terms-section h4 {
            font-size: 10px;
            font-weight: bold;
            color: #3730a3;
            margin-bottom: 4px;
        }
        .terms-section p {
            font-size: 10px;
            color: #1e40af;
            line-height: 1.5;
        }
        .disclaimer {
            margin-top: 15px;
            padding: 10px 14px;
            background: #fef2f2;
            border: 1px solid #fca5a5;
            border-radius: 6px;
            font-size: 10px;
            color: #991b1b;
            text-align: center;
            font-weight: 600;
        }
        .footer {
            margin-top: 30px;
            padding-top: 20px;
            border-top: 1px solid #e2e8f0;
            text-align: center;
            font-size: 9px;
            color: #94a3b8;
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
                                @if($company->tax_number)<br>Tax No: {{ $company->tax_number }}@endif
                            </div>
                        @endif
                    </div>
                </td>
                <td style="width: 40%; text-align: right;">
                    <div class="proforma-title">{{ __('PROFORMA INVOICE') }}</div>
                    <div class="proforma-no">{{ $proforma->proforma_number }}</div>
                    <div class="proforma-meta">
                        Date: {{ $proforma->proforma_date?->format($dateFormat) }}<br>
                        @if($proforma->valid_until)
                            Valid Until: {{ $proforma->valid_until?->format($dateFormat) }}<br>
                        @endif
                        @if($proforma->expected_ship_date)
                            Expected Ship: {{ $proforma->expected_ship_date?->format($dateFormat) }}<br>
                        @endif
                        @if($proforma->branch)
                            Branch: {{ $proforma->branch->name }}<br>
                        @endif
                        Status: <span class="status-badge status-{{ strtolower($proforma->status) }}">{{ $proforma->status }}</span>
                    </div>
                </td>
            </tr>
        </table>
    </div>

    @if($proforma->valid_until)
    <div class="validity-banner">
        This proforma invoice is valid until {{ $proforma->valid_until?->format($dateFormat) }}. Prices and availability are subject to confirmation upon order placement.
    </div>
    @endif

    <div class="billing-section">
        <table class="billing-table">
            <tr>
                <td>
                    <div class="section-label">{{ __('Bill To') }}</div>
                    @if($proforma->customer)
                        <div class="customer-name">{{ $proforma->customer->name }}</div>
                        <div class="customer-info">
                            @if($proforma->customer->code)Code: {{ $proforma->customer->code }}<br>@endif
                            @if($proforma->customer->phone)Phone: {{ $proforma->customer->phone }}<br>@endif
                            @if($proforma->customer->email)Email: {{ $proforma->customer->email }}<br>@endif
                            @if($proforma->customer->address){{ $proforma->customer->address }}<br>@endif
                            @if($proforma->customer->tax_number)Tax No: {{ $proforma->customer->tax_number }}@endif
                        </div>
                    @else
                        <div class="customer-name">{{ __('Walk-in Customer') }}</div>
                    @endif
                </td>
                <td style="text-align: right;">
                    <div class="section-label">{{ __('Prepared By') }}</div>
                    <div class="customer-info">
                        {{ $proforma->salesPerson?->name ?? $proforma->creator?->name ?? 'System' }}
                    </div>
                </td>
            </tr>
        </table>
    </div>

    <table class="items-table">
        <thead>
            <tr>
                <th style="width: 5%;">#</th>
                <th style="width: 33%;">{{ __('Product') }}</th>
                <th style="width: 12%;" class="center">{{ __('Stock Status') }}</th>
                <th style="width: 10%;" class="right">Qty</th>
                <th style="width: 12%;" class="right">{{ __('Unit Price') }}</th>
                <th style="width: 10%;" class="right">{{ __('Discount') }}</th>
                <th style="width: 8%;" class="right">Tax</th>
                <th style="width: 15%;" class="right">{{ __('Line Total') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach($proforma->items as $index => $item)
                <tr>
                    <td>{{ $index + 1 }}</td>
                    <td>
                        {{ $item->product?->name ?? 'N/A' }}
                        @if($item->product?->sku)
                            <br><span style="font-size: 9px; color: #94a3b8;">SKU: {{ $item->product->sku }}</span>
                        @endif
                    </td>
                    <td class="center">
                        @if($item->out_of_stock)
                            <span class="stock-badge stock-out">{{ __('Out of Stock') }}</span>
                        @elseif($item->product?->track_stock)
                            <span class="stock-badge stock-in">{{ $fmtNum($item->available_qty) }} Avail</span>
                        @else
                            <span style="font-size: 9px; color: #94a3b8;">N/A</span>
                        @endif
                    </td>
                    <td class="right">{{ $fmtNum($item->quantity) }}</td>
                    <td class="right">{{ $fmt($item->unit_price) }}</td>
                    <td class="right">
                        @if($item->discount_type === 'NONE')
                            —
                        @else
                            {{ $fmt($item->discount_amount) }}
                        @endif
                    </td>
                    <td class="right">{{ $fmt($item->tax_amount) }}</td>
                    <td class="right" style="font-weight: 600;">{{ $fmt($item->line_total) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="totals-section">
        <table class="totals-table">
            <tr>
                <td class="label">{{ __('Gross Subtotal') }}</td>
                <td class="value">{{ $fmt($proforma->gross_subtotal) }}</td>
            </tr>
            @if((float) $proforma->discount_total > 0)
            <tr>
                <td class="label">{{ __('Total Discount') }}</td>
                <td class="value">-{{ $fmt($proforma->discount_total) }}</td>
            </tr>
            @endif
            <tr>
                <td class="label">{{ __('Net Subtotal') }}</td>
                <td class="value">{{ $fmt($proforma->net_subtotal) }}</td>
            </tr>
            <tr>
                <td class="label">{{ __('Total Tax') }}</td>
                <td class="value">{{ $fmt($proforma->tax_total) }}</td>
            </tr>
            @if((float) $proforma->invoice_discount_amount > 0)
            <tr>
                <td class="label">{{ __('Invoice Discount') }}</td>
                <td class="value">-{{ $fmt($proforma->invoice_discount_amount) }}</td>
            </tr>
            @endif
            @if((float) $proforma->order_tax_amount > 0)
            <tr>
                <td class="label">{{ __('Order Tax') }}</td>
                <td class="value">{{ $fmt($proforma->order_tax_amount) }}</td>
            </tr>
            @endif
            <tr class="grand-total">
                <td class="label">{{ __('Grand Total') }}</td>
                <td class="value">{{ $fmt($proforma->grand_total) }}</td>
            </tr>
        </table>
    </div>

    @if($proforma->payment_terms)
    <div class="terms-section">
        <h4>{{ __('Payment Terms') }}</h4>
        <p>{{ $proforma->payment_terms }}</p>
    </div>
    @endif

    @if($proforma->notes)
    <div class="notes-section">
        <h4>Terms &amp; Notes</h4>
        <p>{{ $proforma->notes }}</p>
    </div>
    @endif

    <div class="disclaimer">
        This is a proforma invoice. No goods have been shipped and no payment is due until a formal invoice is issued upon order confirmation.
    </div>

    <div class="footer">
        <p>Generated on {{ now($timezone)->format($dateFormat . ' H:i') }}</p>
    </div>
</body>
</html>
