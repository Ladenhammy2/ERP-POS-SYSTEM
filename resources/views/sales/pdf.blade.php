<!DOCTYPE html>
<html>
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
    <title>Invoice {{ $sale->invoice_no }}</title>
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
            color: #4b5563;
            background: #ffffff;
            margin: 0;
            padding: 0;
        }
        .page {
            position: relative;
            width: 100%;
            min-height: 297mm;
        }
        .page-content {
            position: relative;
            z-index: 1;
            padding: 14mm 14mm 18mm;
        }
        .page-content.with-letterhead {
            padding-top: 48mm;
            padding-bottom: 34mm;
        }
        .letterhead-banner {
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: 297mm;
            z-index: 0;
        }
        .letterhead-banner img {
            width: 100%;
            height: 297mm;
            display: block;
        }
        .brand-table,
        .meta-table,
        .party-table,
        .line-items,
        .bottom-table,
        .payments-table,
        .totals-table {
            width: 100%;
            border-collapse: collapse;
        }
        .brand-block {
            margin-bottom: 12px;
        }
        .brand-logo {
            width: 74px;
            height: auto;
        }
        .brand-placeholder {
            width: 74px;
            height: 74px;
            border-radius: 6px;
            background: #2f93ee;
            color: #ffffff;
            font-size: 16px;
            font-weight: bold;
            text-align: center;
            line-height: 74px;
        }
        .brand-name {
            font-size: 18px;
            font-weight: bold;
            color: #1f2937;
            margin-bottom: 4px;
        }
        .brand-info {
            font-size: 10px;
            line-height: 1.5;
            color: #6b7280;
        }
        .rule {
            border-top: 1px solid #d6dbe3;
            margin: 8px 0 14px;
        }
        .meta-table td {
            width: 33.33%;
            font-size: 10px;
            color: #8b97a8;
            padding: 0 0 8px;
            vertical-align: top;
        }
        .meta-center {
            text-align: center;
        }
        .meta-right {
            text-align: right;
        }
        .meta-label {
            font-weight: bold;
            color: #3f4854;
        }
        .meta-value {
            color: #6f7d90;
            font-weight: 600;
        }
        .section-label {
            font-size: 10px;
            font-weight: bold;
            text-transform: uppercase;
            color: #2f93ee;
            letter-spacing: 0.6px;
            margin-bottom: 6px;
        }
        .party-table {
            margin-bottom: 16px;
        }
        .party-table td {
            vertical-align: top;
        }
        .party-left {
            width: 70%;
            padding-right: 18px;
        }
        .party-right {
            width: 30%;
            text-align: right;
        }
        .to-table {
            width: 100%;
            border-collapse: collapse;
        }
        .to-table td {
            padding: 2px 0;
            vertical-align: top;
            font-size: 10px;
            color: #6b7280;
        }
        .to-label {
            width: 78px;
            font-weight: bold;
            color: #3f4854;
        }
        .to-value {
            color: #6b7280;
            font-weight: 600;
        }
        .amount-due-box {
            width: 165px;
            margin-left: auto;
        }
        .amount-due-title {
            background: #29323d;
            color: #ffffff;
            text-align: center;
            font-size: 9px;
            font-weight: bold;
            padding: 6px 8px;
        }
        .amount-due-value {
            background: {{ $company?->invoice_header_color ?: '#2f93ee' }};
            color: #ffffff;
            text-align: center;
            font-size: 16px;
            font-weight: bold;
            padding: 8px 10px;
            white-space: nowrap;
        }
        .line-items {
            margin-bottom: 18px;
        }
        .line-items thead th {
            background: {{ $company?->invoice_header_color ?: '#2f93ee' }};
            color: #ffffff;
            font-size: 10px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            padding: 8px 10px;
            text-align: left;
        }
        .line-items thead th.right,
        .line-items tbody td.right {
            text-align: right;
        }
        .line-items tbody td {
            padding: 9px 10px;
            border-bottom: 1px solid #edf1f5;
            font-size: 10px;
            color: #596579;
            vertical-align: top;
        }
        .product-name {
            font-weight: 700;
            color: #4b5563;
        }
        .product-meta {
            font-size: 9px;
            color: #98a2b3;
            margin-top: 2px;
        }
        .bottom-table {
            margin-top: 4px;
        }
        .bottom-table td {
            vertical-align: top;
        }
        .payments-cell {
            width: 46%;
            padding-right: 16px;
        }
        .totals-cell {
            width: 54%;
        }
        .payments-table td {
            padding: 3px 0;
            font-size: 10px;
            color: #6b7280;
        }
        .payments-table .payment-amount {
            text-align: right;
            font-weight: 600;
            color: #4b5563;
        }
        .payments-table .payment-muted {
            color: #9aa5b5;
            font-size: 9px;
        }
        .payments-table .total-paid-row td {
            padding-top: 8px;
            font-weight: bold;
            color: #3f4854;
        }
        .totals-wrap {
            background: #f7f8fa;
            padding: 10px 14px;
        }
        .totals-table td {
            padding: 4px 0;
            font-size: 10px;
            color: #4b5563;
        }
        .totals-table .label {
            width: 55%;
            font-weight: 600;
        }
        .totals-table .value {
            width: 45%;
            text-align: right;
            font-weight: 600;
        }
        .totals-table .grand-total td {
            padding-top: 8px;
            font-size: 12px;
            font-weight: bold;
            color: #29323d;
        }
        .terms {
            margin-top: 26px;
            font-size: 10px;
            color: #6b7280;
            line-height: 1.6;
        }
        .terms-title {
            color: #2f93ee;
            font-weight: bold;
            margin-bottom: 2px;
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
        $invoiceDate = $sale->sale_date ?: $sale->created_at;
        $issueDate = $sale->created_at ? $sale->created_at->copy()->timezone($timezone) : $invoiceDate;
        $customerAddressParts = array_filter([
            $sale->customer->address ?? null,
            $sale->customer->city ?? null,
            $sale->customer->state ?? null,
            $sale->customer->country ?? null,
        ]);
        $customerAddress = implode(', ', $customerAddressParts);
        $taxAmount = (float) ($sale->tax_total ?? 0) + (float) ($sale->order_tax_amount ?? 0);
        $discountAmount = (float) ($sale->discount_total ?? 0) + (float) ($sale->invoice_discount_amount ?? 0);
        $shippingAmount = (float) ($sale->shipping_charges ?? 0);
        $amountPaid = (float) ($sale->amount_paid ?? 0);
        $amountDue = (float) ($sale->balance_due ?? 0);
        $totalTendered = (float) ($sale->payments?->sum('tendered_amount') ?? 0);
        $totalChange = (float) ($sale->payments?->sum('change_given') ?? 0);
        $termsText = trim((string) ($sale->notes ?: ($company?->description ?: 'Thank you for your business.')));
        $paymentCount = $sale->payments?->count() ?? 0;
    @endphp

    <div class="page">
        @if($letterheadBase64 ?? null)
            <div class="letterhead-banner">
                <img src="data:{{ $letterheadMime ?? 'image/png' }};base64,{{ $letterheadBase64 }}" alt="Company Letterhead">
            </div>
        @endif

        <div class="page-content{{ ($letterheadBase64 ?? null) ? ' with-letterhead' : '' }}">
    <table class="meta-table">
        <tr>
            <td>
                <span class="meta-label">Date:</span>
                <span class="meta-value">{{ $invoiceDate ? $invoiceDate->format($dateFormat) : '—' }}</span>
            </td>
            <td class="meta-center">
                <span class="meta-label">Issue Date:</span>
                <span class="meta-value">{{ $issueDate ? $issueDate->format($dateFormat) : '—' }}</span>
            </td>
            <td class="meta-right">
                <span class="meta-label">Invoice No:</span>
                <span class="meta-value">{{ $sale->invoice_no }}</span>
            </td>
        </tr>
    </table>

    <div class="rule"></div>

    <table class="party-table">
        <tr>
            <td class="party-left">
                <div class="section-label">To</div>
                <table class="to-table">
                    <tr>
                        <td class="to-label">Name #</td>
                        <td class="to-value">{{ $sale->customer?->name ?: 'Walk-in Customer' }}</td>
                    </tr>
                    <tr>
                        <td class="to-label">Phone #</td>
                        <td class="to-value">{{ $sale->customer?->phone ?: '—' }}</td>
                    </tr>
                    <tr>
                        <td class="to-label">E-mail #</td>
                        <td class="to-value">{{ $sale->customer?->email ?: '—' }}</td>
                    </tr>
                    <tr>
                        <td class="to-label">Address #</td>
                        <td class="to-value">{{ $customerAddress ?: '—' }}</td>
                    </tr>
                </table>
            </td>
            <td class="party-right">
                <table class="amount-due-box">
                    <tr>
                        <td class="amount-due-title">{{ __('Amount Due') }}</td>
                    </tr>
                    <tr>
                        <td class="amount-due-value">{{ $fmt($amountDue) }}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <div class="rule"></div>

    <table class="line-items">
        <thead>
            <tr>
                <th style="width: 46%;">{{ __('Product') }}</th>
                <th style="width: 16%;" class="right">{{ __('Unit Price') }}</th>
                <th style="width: 12%;" class="right">{{ __('Quantity') }}</th>
                <th style="width: 12%;" class="right">{{ __('Discount') }}</th>
                <th style="width: 14%;" class="right">{{ __('Total') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach($sale->items as $item)
                <tr>
                    <td>
                        <div class="product-name">{{ strtoupper($item->product?->name ?? 'N/A') }}</div>
                        @if($item->product?->sku || $item->batch)
                            <div class="product-meta">
                                @if($item->product?->sku)SKU: {{ $item->product->sku }}@endif
                                @if($item->product?->sku && $item->batch) • @endif
                                @if($item->batch)Batch: {{ $item->batch->batch_number }}@endif
                            </div>
                        @endif
                    </td>
                    <td class="right">{{ $fmt($item->unit_price) }}</td>
                    <td class="right">{{ $fmtNum($item->quantity) }}</td>
                    <td class="right">
                        @if(((string) $item->discount_type) === 'NONE' || (float) $item->discount_amount <= 0)
                            {{ $fmt(0) }}
                        @else
                            {{ $fmt($item->discount_amount) }}
                        @endif
                    </td>
                    <td class="right">{{ $fmt($item->line_total) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="bottom-table">
        <tr>
            <td class="payments-cell">
                <table class="payments-table">
                    <tr>
                        <td>{{ $invoiceDate ? $invoiceDate->format($dateFormat) : '—' }}</td>
                        <td></td>
                    </tr>
                    <tr>
                        <td>{{ $paymentCount }} Payment{{ $paymentCount === 1 ? '' : 's' }}</td>
                        <td class="payment-amount">{{ $fmt($amountPaid) }}</td>
                    </tr>
                    @foreach($sale->payments as $payment)
                        @if($payment->reference_no)
                            <tr>
                                <td class="payment-muted">Ref: {{ $payment->reference_no }}</td>
                                <td></td>
                            </tr>
                        @endif
                    @endforeach
                    <tr class="total-paid-row">
                        <td>{{ __('Total Paid') }}</td>
                        <td class="payment-amount">{{ $fmt($amountPaid) }}</td>
                    </tr>
                    @if($totalChange > 0)
                        <tr>
                            <td class="payment-muted">{{ __('Tendered') }}</td>
                            <td class="payment-amount">{{ $fmt($totalTendered > 0 ? $totalTendered : $amountPaid + $totalChange) }}</td>
                        </tr>
                        <tr>
                            <td class="payment-muted">{{ __('Change Given') }}</td>
                            <td class="payment-amount">{{ $fmt($totalChange) }}</td>
                        </tr>
                    @endif
                </table>
            </td>
            <td class="totals-cell">
                <div class="totals-wrap">
                    <table class="totals-table">
                        <tr>
                            <td class="label">{{ __('Sub Total') }}</td>
                            <td class="value">{{ $fmt($sale->gross_subtotal) }}</td>
                        </tr>
                        <tr>
                            <td class="label">Tax</td>
                            <td class="value">{{ $fmt($taxAmount) }}</td>
                        </tr>
                        <tr>
                            <td class="label">{{ __('Discount') }}</td>
                            <td class="value">{{ $fmt($discountAmount) }}</td>
                        </tr>
                        <tr>
                            <td class="label">{{ __('Shipping') }}</td>
                            <td class="value">{{ $fmt($shippingAmount) }}</td>
                        </tr>
                        <tr class="grand-total">
                            <td class="label">{{ __('Grand Total') }}</td>
                            <td class="value">{{ $fmt($sale->grand_total) }}</td>
                        </tr>
                    </table>
                </div>
            </td>
        </tr>
    </table>

    <div class="terms">
        <div class="terms-title">Terms &amp; Conditions</div>
        <div>{{ $termsText }}</div>
        <div>{{ __('Thank you for your business.') }}</div>
    </div>
        </div>
    </div>
</body>
</html>
