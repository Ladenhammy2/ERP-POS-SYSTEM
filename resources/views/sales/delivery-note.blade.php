<!DOCTYPE html>
<html>
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
    <title>Delivery Note {{ $sale->invoice_no }}</title>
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
            color: #334155;
            background: #ffffff;
            padding: 34px 40px;
        }
        .sheet {
            min-height: 760px;
        }
        .header-table,
        .info-table,
        .items-table,
        .summary-table,
        .bottom-table {
            width: 100%;
            border-collapse: collapse;
        }
        .header-table td,
        .info-table td,
        .bottom-table td {
            vertical-align: top;
        }
        .title {
            font-size: 18px;
            font-weight: bold;
            letter-spacing: 3px;
            color: #273444;
            margin-bottom: 10px;
        }
        .company-name {
            font-size: 16px;
            font-weight: bold;
            color: #273444;
            margin-bottom: 3px;
        }
        .company-details {
            font-size: 10px;
            color: #64748b;
            line-height: 1.55;
        }
        .logo-cell {
            text-align: right;
            width: 150px;
        }
        .logo {
            width: 86px;
            height: auto;
            display: inline-block;
        }
        .logo-placeholder {
            width: 86px;
            height: 46px;
            border: 1px solid #e5e7eb;
            background: #f8fafc;
            color: #94a3b8;
            font-size: 12px;
            font-weight: bold;
            line-height: 46px;
            text-align: center;
            display: inline-block;
        }
        .accent-rule {
            border-top: 2px solid #e16b52;
            margin: 10px 0 12px;
        }
        .info-table {
            margin-bottom: 18px;
        }
        .info-col {
            width: 33.33%;
            padding-right: 16px;
        }
        .info-col:last-child {
            padding-right: 0;
        }
        .section-title {
            font-size: 10px;
            font-weight: bold;
            color: #5b6675;
            text-transform: uppercase;
            margin-bottom: 4px;
        }
        .section-text {
            font-size: 10px;
            color: #64748b;
            line-height: 1.55;
        }
        .meta-grid {
            width: 100%;
            border-collapse: collapse;
        }
        .meta-grid td {
            padding: 2px 0;
            font-size: 10px;
        }
        .meta-label {
            width: 55%;
            color: #5b6675;
            font-weight: bold;
            text-transform: uppercase;
        }
        .meta-value {
            width: 45%;
            text-align: right;
            color: #64748b;
            font-weight: 600;
            white-space: nowrap;
        }
        .items-table {
            margin-bottom: 12px;
            border: 1px solid #e5e7eb;
        }
        .items-table th {
            font-size: 10px;
            font-weight: bold;
            color: #273444;
            text-transform: uppercase;
            text-align: left;
            padding: 7px 8px;
            border-right: 1px solid #e5e7eb;
            border-bottom: 2px solid #e16b52;
            background: #ffffff;
        }
        .items-table th:last-child,
        .items-table td:last-child {
            border-right: none;
        }
        .items-table td {
            font-size: 10px;
            color: #475569;
            padding: 7px 8px;
            border-right: 1px solid #e5e7eb;
            border-bottom: 1px solid #e5e7eb;
        }
        .items-table tbody tr:last-child td {
            border-bottom: none;
        }
        .right {
            text-align: right;
        }
        .bottom-table {
            margin-top: 6px;
        }
        .signature-cell {
            width: 42%;
            padding-right: 24px;
        }
        .summary-cell {
            width: 58%;
        }
        .signature-line {
            width: 72%;
            border-top: 1px solid #cbd5e1;
            margin-top: 26px;
            padding-top: 4px;
            font-size: 10px;
            color: #475569;
        }
        .summary-wrap {
            width: 240px;
            margin-left: auto;
        }
        .summary-table td {
            padding: 3px 0;
            font-size: 10px;
            color: #475569;
        }
        .summary-label {
            width: 64%;
        }
        .summary-value {
            width: 36%;
            text-align: right;
            font-weight: 600;
            white-space: nowrap;
        }
        .summary-accent td {
            border-top: 2px solid #e16b52;
            padding-top: 5px;
        }
        .summary-total td {
            font-weight: bold;
            color: #273444;
        }
        .terms {
            margin-top: 22px;
            text-align: center;
        }
        .thanks {
            color: #e16b52;
            font-size: 10px;
            font-weight: bold;
            margin-bottom: 2px;
        }
        .terms-title {
            color: #273444;
            font-size: 10px;
            font-weight: bold;
            margin-bottom: 4px;
        }
        .terms-text {
            color: #64748b;
            font-size: 10px;
            line-height: 1.55;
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
        $deliveryAddress = trim((string) ($sale->shipping_address ?: ($sale->customer->address ?? '')));
        $shippingAddress = trim((string) implode(', ', array_filter([
            $sale->customer->address ?? null,
            $sale->customer->city ?? null,
            $sale->customer->state ?? null,
            $sale->customer->country ?? null,
        ])));
        $displayCompanyName = $company?->name ?: ($company?->legal_name ?: 'Company');
        $companyLocation = trim((string) implode(', ', array_filter([
            $company?->city,
            $company?->state,
            $company?->postal_code,
            $company?->country,
        ])));
        $paymentTermsRaw = trim((string) ($sale->customer?->payment_terms ?? ''));
        $paymentTermsDays = preg_match('/(\d+)/', $paymentTermsRaw, $matches) ? (int) $matches[1] : null;
        $dueDate = $sale->sale_date
            ? ($paymentTermsDays !== null ? $sale->sale_date->copy()->addDays($paymentTermsDays) : $sale->sale_date)
            : null;
        $totalTax = (float) ($sale->tax_total ?? 0) + (float) ($sale->order_tax_amount ?? 0);
        $taxRate = (float) ($sale->order_tax_rate ?? 0);
        $termsDescription = $paymentTermsDays !== null
            ? 'Payment is due in ' . $paymentTermsDays . ' days.'
            : ($paymentTermsRaw ?: 'Payment terms as agreed.');
    @endphp

    <div class="sheet">
        <table class="header-table">
            <tr>
                <td>
                    <div class="title">{{ __('DELIVERY NOTE') }}</div>
                    <div class="company-name">{{ $displayCompanyName }}</div>
                    <div class="company-details">
                        @if($companyLocation){{ $companyLocation }}<br>@endif
                    </div>
                </td>
                <td class="logo-cell">
                    @if($logoBase64)
                        <img src="data:{{ $logoMime ?? 'image/png' }};base64,{{ $logoBase64 }}" alt="Company Logo" class="logo">
                    @else
                        <div class="logo-placeholder">{{ __('LOGO') }}</div>
                    @endif
                </td>
            </tr>
        </table>

        <div class="accent-rule"></div>

        <table class="info-table">
            <tr>
                <td class="info-col">
                    <div class="section-title">{{ __('Deliver To') }}</div>
                    <div class="section-text">
                        {{ $sale->delivered_to ?: ($sale->customer?->name ?? 'Walk-in Customer') }}<br>
                        {{ $deliveryAddress ?: 'No delivery address provided.' }}
                    </div>
                </td>
                <td class="info-col">
                    <div class="section-title">{{ __('Ship To') }}</div>
                    <div class="section-text">
                        {{ $sale->customer?->name ?? 'Walk-in Customer' }}<br>
                        {{ $shippingAddress ?: ($deliveryAddress ?: 'No shipping address provided.') }}
                    </div>
                </td>
                <td class="info-col">
                    <table class="meta-grid">
                        <tr>
                            <td class="meta-label">Delivery #</td>
                            <td class="meta-value">{{ $sale->invoice_no }}</td>
                        </tr>
                        <tr>
                            <td class="meta-label">{{ __('Delivery Date') }}</td>
                            <td class="meta-value">{{ $sale->sale_date?->format($dateFormat) ?: '—' }}</td>
                        </tr>
                        <tr>
                            <td class="meta-label">P.O. #</td>
                            <td class="meta-value">{{ $sale->shipping_document ?: '—' }}</td>
                        </tr>
                        <tr>
                            <td class="meta-label">{{ __('Due Date') }}</td>
                            <td class="meta-value">{{ $dueDate?->format($dateFormat) ?: '—' }}</td>
                        </tr>
                    </table>
                </td>
            </tr>
        </table>

        <table class="items-table">
            <thead>
                <tr>
                    <th style="width: 10%;">Qty</th>
                    <th style="width: 48%;">{{ __('Description') }}</th>
                    <th style="width: 20%;" class="right">{{ __('Unit Price') }}</th>
                    <th style="width: 22%;" class="right">{{ __('Amount') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach($sale->items as $item)
                    <tr>
                        <td>{{ rtrim(rtrim(number_format((float) $item->quantity, (int) $precision, '.', ''), '0'), '.') }}</td>
                        <td>{{ strtoupper($item->product?->name ?? 'N/A') }}</td>
                        <td class="right">{{ $fmt($item->unit_price) }}</td>
                        <td class="right">{{ $fmt($item->line_total) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        <table class="bottom-table">
            <tr>
                <td class="signature-cell">
                    <div class="signature-line">{{ __('Signature') }}</div>
                </td>
                <td class="summary-cell">
                    <div class="summary-wrap">
                        <table class="summary-table">
                            <tr>
                                <td class="summary-label">{{ __('Sub-Total') }}</td>
                                <td class="summary-value">{{ $fmt($sale->gross_subtotal) }}</td>
                            </tr>
                            <tr>
                                <td class="summary-label">Sales Tax ({{ number_format($taxRate, (int) $precision) }}%)</td>
                                <td class="summary-value">{{ $fmt($totalTax) }}</td>
                            </tr>
                            <tr class="summary-accent summary-total">
                                <td class="summary-label">{{ __('TOTAL') }}</td>
                                <td class="summary-value">{{ $fmt($sale->grand_total) }}</td>
                            </tr>
                        </table>
                    </div>
                </td>
            </tr>
        </table>

        <div class="terms">
            <div class="thanks">{{ __('THANK YOU...') }}</div>
            <div class="terms-title">TERMS &amp; CONDITIONS</div>
            <div class="terms-text">
                {{ $termsDescription }}<br>
                Please make cheques payable to {{ $displayCompanyName }}.
            </div>
        </div>
    </div>
</body>
</html>
