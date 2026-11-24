<!DOCTYPE html>
<html>
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
    <title>Packing Slip {{ $sale->invoice_no }}</title>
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
            padding: 28px;
        }
        .sheet {
            border: 1px solid #d9edf9;
            padding: 16px 16px 12px;
            min-height: 730px;
        }
        .title {
            font-size: 22px;
            font-weight: bold;
            letter-spacing: 3px;
            color: {{ $company?->invoice_header_color ?: '#2f93ee' }};
            margin-bottom: 8px;
        }
        .top-meta {
            font-size: 10px;
            color: #7c8aa0;
            margin-bottom: 12px;
        }
        .top-meta strong {
            color: #5d6b7d;
        }
        .company-row,
        .party-row,
        .items-table,
        .order-box,
        .order-box table {
            width: 100%;
            border-collapse: collapse;
        }
        .company-row {
            margin-bottom: 12px;
        }
        .company-row td {
            vertical-align: top;
        }
        .company-left {
            width: 66%;
            padding-right: 16px;
        }
        .company-right {
            width: 34%;
            text-align: right;
        }
        .company-name {
            font-size: 12px;
            font-weight: bold;
            color: #536274;
            margin-bottom: 2px;
        }
        .company-details {
            font-size: 10px;
            color: #5f6f83;
            line-height: 1.55;
        }
        .company-logo {
            width: 54px;
            height: auto;
            display: inline-block;
            margin-bottom: 6px;
        }
        .company-logo-placeholder {
            width: 54px;
            height: 54px;
            line-height: 54px;
            text-align: center;
            display: inline-block;
            background: #eff6ff;
            color: {{ $company?->invoice_header_color ?: '#2f93ee' }};
            font-size: 12px;
            font-weight: bold;
            border: 1px solid #dbeafe;
            margin-bottom: 6px;
        }
        .company-right-name {
            font-size: 10px;
            font-weight: bold;
            color: #5d6b7d;
            text-transform: uppercase;
        }
        .company-right-tagline {
            font-size: 10px;
            color: #7c8aa0;
        }
        .divider {
            border-top: 2px solid {{ $company?->invoice_header_color ?: '#2f93ee' }};
            margin: 10px 0 8px;
        }
        .party-row {
            margin-bottom: 14px;
        }
        .party-row td {
            vertical-align: top;
        }
        .party-col {
            width: 32%;
            padding-right: 10px;
        }
        .party-col:last-child {
            padding-right: 0;
        }
        .section-title {
            font-size: 10px;
            font-weight: bold;
            color: #5d6b7d;
            margin-bottom: 4px;
        }
        .section-text {
            font-size: 10px;
            color: #5f6f83;
            line-height: 1.5;
        }
        .order-box th {
            background: {{ $company?->invoice_header_color ?: '#2f93ee' }};
            color: #ffffff;
            font-size: 10px;
            font-weight: bold;
            padding: 6px 8px;
            text-align: left;
            border: 1px solid #b7d7fb;
        }
        .order-box td {
            font-size: 10px;
            color: #4b5563;
            font-weight: 600;
            padding: 7px 8px;
            border: 1px solid #dbe7f3;
            background: #ffffff;
        }
        .items-table {
            margin-top: 4px;
        }
        .items-table th {
            background: {{ $company?->invoice_header_color ?: '#2f93ee' }};
            color: #ffffff;
            font-size: 10px;
            font-weight: bold;
            padding: 7px 8px;
            text-align: left;
            border: 1px solid #b7d7fb;
        }
        .items-table th.center,
        .items-table td.center {
            text-align: center;
        }
        .items-table td {
            font-size: 10px;
            color: #4b5563;
            padding: 6px 8px;
            border: 1px solid #dbe7f3;
            height: 24px;
            vertical-align: top;
        }
        .item-no {
            width: 14%;
        }
        .item-desc {
            width: 66%;
        }
        .item-qty {
            width: 20%;
        }
        .footer {
            margin-top: 16px;
            text-align: center;
        }
        .footer-title {
            font-size: 12px;
            font-weight: bold;
            letter-spacing: 1px;
            color: {{ $company?->invoice_header_color ?: '#2f93ee' }};
            margin-bottom: 4px;
        }
        .footer-text {
            font-size: 9px;
            color: #8a97a8;
            line-height: 1.5;
        }
    </style>
</head>
<body>
    @php
        $dateFormat = $company?->date_format ?: 'd/m/Y';
        $timezone = $company?->timezone ?: config('app.timezone', 'UTC');
        $precision = $precision ?? ($company?->default_currency_precision ?? 2);
        $shippingAddress = trim((string) ($sale->shipping_address ?: ($sale->customer->address ?? '')));
        $billingAddress = trim((string) implode(', ', array_filter([
            $sale->customer->address ?? null,
            $sale->customer->city ?? null,
            $sale->customer->state ?? null,
            $sale->customer->country ?? null,
        ])));
        $displayCompanyName = $company?->name ?: ($company?->legal_name ?: 'Company');
        $displayCompanyLegalName = $company?->legal_name ?: $displayCompanyName;
        $companyLocation = trim((string) implode(', ', array_filter([
            $company?->city,
            $company?->state,
            $company?->postal_code,
            $company?->country,
        ])));
        $companyTagline = trim((string) ($company?->description ?: ''));
        $footerCompanyBits = array_filter([
            $company?->address,
            $companyLocation,
            $company?->phone ? 'Phone: ' . $company->phone : null,
            $company?->email ? 'Email: ' . $company->email : null,
            $company?->website ? 'Website: ' . $company->website : null,
        ]);
        $rowCount = max(14, $sale->items->count() + 6);
        $jobValue = $sale->branch?->code ?: ($sale->branch?->name ?: '—');
    @endphp

    <div class="sheet">
        <div class="title">{{ __('PACKING SLIP') }}</div>
        <div class="top-meta"><strong>Date:</strong> {{ $sale->sale_date?->format($dateFormat) ?: now($timezone)->format($dateFormat) }}</div>

        <table class="company-row">
            <tr>
                <td class="company-left">
                    <div class="company-name">{{ $displayCompanyName }}</div>
                    <div class="company-details">
                        @if($company?->legal_name && $company->legal_name !== $displayCompanyName)
                            {{ $company->legal_name }}<br>
                        @endif
                        @if($company?->address){{ $company->address }}<br>@endif
                        @if($companyLocation){{ $companyLocation }}<br>@endif
                        @if($company?->phone)Phone: {{ $company->phone }}<br>@endif
                        @if($company?->email)Email: {{ $company->email }}<br>@endif
                        @if($company?->website)Website: {{ $company->website }}@endif
                    </div>
                </td>
                <td class="company-right">
                    @if($logoBase64)
                        <img src="data:{{ $logoMime ?? 'image/png' }};base64,{{ $logoBase64 }}" alt="Company Logo" class="company-logo">
                    @else
                        <div class="company-logo-placeholder">{{ __('LOGO') }}</div>
                    @endif
                    <div class="company-right-name">{{ strtoupper($displayCompanyLegalName) }}</div>
                    @if($companyTagline)
                        <div class="company-right-tagline">{{ $companyTagline }}</div>
                    @endif
                </td>
            </tr>
        </table>

        <div class="divider"></div>

        <table class="party-row">
            <tr>
                <td class="party-col">
                    <div class="section-title">{{ __('Ship To') }}</div>
                    <div class="section-text">
                        {{ $sale->customer?->name ?? 'Walk-in Customer' }}<br>
                        {{ $shippingAddress ?: 'No shipping address provided.' }}<br>
                        @if($sale->customer?->phone)Phone: {{ $sale->customer->phone }}<br>@endif
                        @if($sale->customer?->email)Email: {{ $sale->customer->email }}@endif
                    </div>
                </td>
                <td class="party-col">
                    <div class="section-title">{{ __('Bill To') }}</div>
                    <div class="section-text">
                        {{ $sale->customer?->name ?? 'Walk-in Customer' }}<br>
                        {{ $billingAddress ?: ($shippingAddress ?: 'No billing address provided.') }}<br>
                        @if($sale->customer?->phone)Phone: {{ $sale->customer->phone }}<br>@endif
                        @if($sale->customer?->email)Email: {{ $sale->customer->email }}@endif
                    </div>
                </td>
                <td class="party-col">
                    <div class="order-box">
                        <table>
                            <tr>
                                <th>{{ __('Order Date') }}</th>
                                <th>{{ __('Order Number') }}</th>
                                <th>Job</th>
                            </tr>
                            <tr>
                                <td>{{ $sale->sale_date?->format($dateFormat) ?: '—' }}</td>
                                <td>{{ $sale->invoice_no }}</td>
                                <td>{{ $jobValue }}</td>
                            </tr>
                        </table>
                    </div>
                </td>
            </tr>
        </table>

        <table class="items-table">
            <thead>
                <tr>
                    <th class="item-no">Item #</th>
                    <th class="item-desc">{{ __('Description') }}</th>
                    <th class="item-qty center">{{ __('Quantity') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach($sale->items as $index => $item)
                    <tr>
                        <td>{{ $index + 1 }}</td>
                        <td>{{ strtoupper($item->product?->name ?? 'N/A') }}</td>
                        <td class="center">{{ rtrim(rtrim(number_format((float) $item->quantity, (int) $precision, '.', ''), '0'), '.') }}</td>
                    </tr>
                @endforeach
                @for($i = $sale->items->count(); $i < $rowCount; $i++)
                    <tr>
                        <td>&nbsp;</td>
                        <td></td>
                        <td class="center"></td>
                    </tr>
                @endfor
            </tbody>
        </table>

        <div class="footer">
            <div class="footer-title">{{ __('THANK YOU FOR YOUR BUSINESS') }}</div>
            <div class="footer-text">{{ implode(' • ', $footerCompanyBits) }}</div>
        </div>
    </div>
</body>
</html>
