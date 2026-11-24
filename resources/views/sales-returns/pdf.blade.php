<!DOCTYPE html>
<html>
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
    <title>Sales Return {{ $salesReturn->return_number }}</title>
    <style>
        @page { margin: 0; }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'DejaVu Sans', Arial, sans-serif;
            font-size: 11px;
            color: #4b5563;
            background: #ffffff;
        }
        .page { position: relative; width: 100%; min-height: 297mm; }
        .page-content { position: relative; z-index: 1; padding: 14mm 14mm 18mm; }
        .page-content.with-letterhead { padding-top: 48mm; padding-bottom: 34mm; }
        .letterhead-banner { position: absolute; top: 0; left: 0; width: 100%; height: 297mm; z-index: 0; }
        .letterhead-banner img { width: 100%; height: 297mm; display: block; }
        .brand-table, .meta-table, .party-table, .line-items, .totals-table, .info-table {
            width: 100%;
            border-collapse: collapse;
        }
        .brand-block { margin-bottom: 12px; }
        .brand-logo { width: 74px; height: auto; }
        .brand-placeholder {
            width: 74px; height: 74px; border-radius: 6px;
            background: #ef4444; color: #ffffff;
            font-size: 16px; font-weight: bold; text-align: center; line-height: 74px;
        }
        .brand-name { font-size: 18px; font-weight: bold; color: #1f2937; margin-bottom: 4px; }
        .brand-info { font-size: 10px; line-height: 1.5; color: #6b7280; }
        .rule { border-top: 1px solid #d6dbe3; margin: 8px 0 14px; }
        .doc-title {
            font-size: 20px; font-weight: bold; color: #ef4444;
            text-transform: uppercase; letter-spacing: 1px; margin-bottom: 4px;
        }
        .doc-subtitle { font-size: 10px; color: #6b7280; margin-bottom: 14px; }
        .meta-table td { width: 33.33%; font-size: 10px; color: #8b97a8; padding: 0 0 8px; vertical-align: top; }
        .meta-center { text-align: center; }
        .meta-right { text-align: right; }
        .meta-label { font-weight: bold; color: #3f4854; }
        .meta-value { color: #6f7d90; font-weight: 600; }
        .section-label {
            font-size: 10px; font-weight: bold; text-transform: uppercase;
            color: #ef4444; letter-spacing: 0.6px; margin-bottom: 6px;
        }
        .party-table { margin-bottom: 16px; }
        .party-table td { vertical-align: top; }
        .party-left { width: 70%; padding-right: 18px; }
        .party-right { width: 30%; text-align: right; }
        .to-table { width: 100%; border-collapse: collapse; }
        .to-table td { padding: 2px 0; vertical-align: top; font-size: 10px; color: #6b7280; }
        .to-label { width: 78px; font-weight: bold; color: #3f4854; }
        .to-value { color: #6b7280; font-weight: 600; }
        .line-items { margin-bottom: 18px; }
        .line-items thead th {
            background: #ef4444; color: #ffffff;
            font-size: 10px; font-weight: bold; text-transform: uppercase;
            letter-spacing: 0.5px; padding: 8px 10px; text-align: left;
        }
        .line-items thead th.right, .line-items tbody td.right { text-align: right; }
        .line-items tbody td {
            padding: 9px 10px; border-bottom: 1px solid #edf1f5;
            font-size: 10px; color: #596579; vertical-align: top;
        }
        .product-name { font-weight: 700; color: #4b5563; }
        .product-meta { font-size: 9px; color: #98a2b3; margin-top: 2px; }
        .condition-badge {
            display: inline-block; font-size: 8px; font-weight: bold;
            padding: 2px 6px; border-radius: 3px; text-transform: uppercase;
        }
        .condition-RESALABLE { background: #d1fae5; color: #065f46; }
        .condition-DAMAGED { background: #fee2e2; color: #991b1b; }
        .condition-DEFECTIVE { background: #fef3c7; color: #92400e; }
        .condition-EXPIRED { background: #fce7f3; color: #9f1239; }
        .condition-OTHER { background: #e5e7eb; color: #374151; }
        .totals-wrap { background: #f7f8fa; padding: 10px 14px; }
        .totals-table td { padding: 4px 0; font-size: 10px; color: #4b5563; }
        .totals-table .label { width: 55%; font-weight: 600; }
        .totals-table .value { width: 45%; text-align: right; font-weight: 600; }
        .totals-table .grand-total td {
            padding-top: 8px; font-size: 12px; font-weight: bold; color: #ef4444;
        }
        .info-section { margin-top: 18px; }
        .info-table td { padding: 3px 0; font-size: 10px; color: #4b5563; }
        .info-table .info-label { width: 40%; font-weight: 600; color: #3f4854; }
        .info-table .info-value { width: 60%; font-weight: 600; }
        .refund-box {
            background: #fef3c7; border: 1px solid #fde68a;
            border-radius: 6px; padding: 10px 14px; margin-top: 14px;
        }
        .refund-box .refund-title {
            font-size: 10px; font-weight: bold; color: #92400e;
            text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 4px;
        }
        .refund-box .refund-amount {
            font-size: 18px; font-weight: bold; color: #b45309;
        }
        .footer {
            margin-top: 26px; font-size: 9px; color: #9aa5b5;
            text-align: center; border-top: 1px solid #edf1f5; padding-top: 8px;
        }
        .signatures { margin-top: 30px; width: 100%; }
        .signatures td { width: 50%; font-size: 10px; color: #6b7280; padding-top: 30px; }
        .sig-left { text-align: left; }
        .sig-right { text-align: right; }
        .sig-line { border-top: 1px solid #d6dbe3; padding-top: 4px; }
    </style>
</head>
<body>
    @php
        $dateFormat = $company?->date_format ?: 'd/m/Y';
        $timezone = $company?->timezone ?: config('app.timezone', 'UTC');
        $fmt = function ($value) use ($currencyCode, $precision) {
            $formatted = number_format((float) $value, (int) $precision, '.', ',');
            return $currencyCode ? $currencyCode . ' ' . $formatted : $formatted;
        };
        $fmtNum = function ($value) use ($precision) {
            return number_format((float) $value, (int) $precision, '.', ',');
        };
        $returnDate = $salesReturn->return_date ?: $salesReturn->created_at;
        $issueDate = $salesReturn->created_at ? $salesReturn->created_at->copy()->timezone($timezone) : $returnDate;
        $originalSale = $salesReturn->originalSale;
        $netSale = (float) $originalSale->grand_total - (float) $salesReturn->return_total;
        $conditionLabels = [
            'RESALABLE' => 'Resalable',
            'DAMAGED' => 'Damaged',
            'DEFECTIVE' => 'Defective',
            'EXPIRED' => 'Expired',
            'OTHER' => 'Other',
        ];
        $reasonLabels = [
            'CUSTOMER_RETURN' => 'Customer Return',
            'DAMAGED' => 'Damaged',
            'WRONG_PRODUCT' => 'Wrong Product',
            'DEFECTIVE' => 'Defective',
            'WRONG_SIZE' => 'Wrong Size',
            'OTHER' => 'Other',
        ];
    @endphp

    <div class="page">
        @if ($letterheadBase64)
            <div class="letterhead-banner">
                <img src="data:{{ $letterheadMime }};base64,{{ $letterheadBase64 }}" alt="Letterhead" />
            </div>
        @endif

        <div class="page-content {{ $letterheadBase64 ? 'with-letterhead' : '' }}">
            {{-- Brand block --}}
            <table class="brand-table">
                <tr>
                    <td style="width: 74px; vertical-align: top;">
                        @if ($logoBase64)
                            <img class="brand-logo" src="data:{{ $logoMime }};base64,{{ $logoBase64 }}" alt="Logo" />
                        @else
                            <div class="brand-placeholder">{{ strtoupper(substr($company?->name ?? 'CO', 0, 2)) }}</div>
                        @endif
                    </td>
                    <td style="vertical-align: top; padding-left: 12px;">
                        <div class="brand-name">{{ $company?->name ?? '' }}</div>
                        <div class="brand-info">
                            {{ $company?->address ?? '' }}<br />
                            @if ($company?->phone) Phone: {{ $company->phone }}<br /> @endif
                            @if ($company?->email) Email: {{ $company->email }}<br /> @endif
                            @if ($company?->tax_number) Tax ID: {{ $company->tax_number }} @endif
                        </div>
                    </td>
                    <td style="vertical-align: top; text-align: right;">
                        <div class="doc-title">{{ $docTitle ?? 'Sales Return' }}</div>
                        <div class="doc-subtitle">{{ $docSubtitle ?? 'Return Receipt' }}</div>
                    </td>
                </tr>
            </table>

            <div class="rule"></div>

            {{-- Meta info --}}
            <table class="meta-table">
                <tr>
                    <td>
                        <div class="meta-label">{{ __('Return No.') }}</div>
                        <div class="meta-value">{{ $salesReturn->return_number }}</div>
                    </td>
                    <td class="meta-center">
                        <div class="meta-label">{{ __('Return Date') }}</div>
                        <div class="meta-value">{{ $returnDate ? $returnDate->format($dateFormat) : '—' }}</div>
                    </td>
                    <td class="meta-right">
                        <div class="meta-label">{{ __('Status') }}</div>
                        <div class="meta-value">{{ ucfirst(strtolower($salesReturn->status)) }}</div>
                    </td>
                </tr>
            </table>

            {{-- Party info --}}
            <div class="section-label">Customer &amp; Original Invoice</div>
            <table class="party-table">
                <tr>
                    <td class="party-left">
                        <table class="to-table">
                            <tr>
                                <td class="to-label">Customer:</td>
                                <td class="to-value">{{ $salesReturn->customer?->name ?? 'Walk-in Customer' }}</td>
                            </tr>
                            @if ($salesReturn->customer?->phone)
                            <tr>
                                <td class="to-label">Phone:</td>
                                <td class="to-value">{{ $salesReturn->customer->phone }}</td>
                            </tr>
                            @endif
                            <tr>
                                <td class="to-label">Reason:</td>
                                <td class="to-value">{{ $reasonLabels[$salesReturn->reason] ?? $salesReturn->reason }}</td>
                            </tr>
                        </table>
                    </td>
                    <td class="party-right">
                        <table class="to-table">
                            <tr>
                                <td class="to-label" style="text-align: right;">Original Invoice:</td>
                                <td class="to-value">{{ $originalSale->invoice_no }}</td>
                            </tr>
                            <tr>
                                <td class="to-label" style="text-align: right;">Sale Date:</td>
                                <td class="to-value">{{ $originalSale->sale_date ? $originalSale->sale_date->format($dateFormat) : '—' }}</td>
                            </tr>
                            <tr>
                                <td class="to-label" style="text-align: right;">Processed By:</td>
                                <td class="to-value">{{ $salesReturn->creator?->name ?? '—' }}</td>
                            </tr>
                        </table>
                    </td>
                </tr>
            </table>

            {{-- Line items --}}
            <div class="section-label">{{ __('Returned Items') }}</div>
            <table class="line-items">
                <thead>
                    <tr>
                        <th style="width: 30%;">{{ __('Product') }}</th>
                        <th class="right" style="width: 10%;">Qty</th>
                        <th class="right" style="width: 15%;">{{ __('Unit Price') }}</th>
                        <th class="right" style="width: 12%;">{{ __('Discount') }}</th>
                        <th class="right" style="width: 13%;">Tax</th>
                        <th class="right" style="width: 20%;">{{ __('Total') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($salesReturn->items as $item)
                        <tr>
                            <td>
                                <div class="product-name">{{ $item->product?->name ?? 'Product #' . $item->product_id }}</div>
                                <div class="product-meta">
                                    @if ($item->product?->sku) SKU: {{ $item->product->sku }} · @endif
                                    <span class="condition-badge condition-{{ $item->return_condition }}">
                                        {{ $conditionLabels[$item->return_condition] ?? $item->return_condition }}
                                    </span>
                                </div>
                            </td>
                            <td class="right">{{ $fmtNum($item->quantity) }}</td>
                            <td class="right">{{ $fmt($item->unit_price) }}</td>
                            <td class="right">{{ $fmt($item->discount_amount) }}</td>
                            <td class="right">{{ $fmt($item->tax_amount) }}</td>
                            <td class="right">{{ $fmt($item->line_total) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            {{-- Totals --}}
            <div style="display: flex; justify-content: flex-end;">
                <div class="totals-wrap" style="width: 50%;">
                    <table class="totals-table">
                        <tr>
                            <td class="label">{{ __('Gross Subtotal') }}</td>
                            <td class="value">{{ $fmt($salesReturn->gross_subtotal) }}</td>
                        </tr>
                        <tr>
                            <td class="label">{{ __('Discount') }}</td>
                            <td class="value">- {{ $fmt($salesReturn->discount_total) }}</td>
                        </tr>
                        <tr>
                            <td class="label">Tax</td>
                            <td class="value">{{ $fmt($salesReturn->tax_total) }}</td>
                        </tr>
                        <tr class="grand-total">
                            <td class="label">{{ __('Return Total') }}</td>
                            <td class="value">{{ $fmt($salesReturn->return_total) }}</td>
                        </tr>
                    </table>
                </div>
            </div>

            {{-- Financial summary --}}
            <div class="info-section">
                <div class="section-label">{{ __('Financial Summary') }}</div>
                <table class="info-table">
                    <tr>
                        <td class="info-label">{{ __('Original Sale Total') }}</td>
                        <td class="info-value">{{ $fmt($originalSale->grand_total) }}</td>
                    </tr>
                    <tr>
                        <td class="info-label">{{ __('Return Total') }}</td>
                        <td class="info-value">- {{ $fmt($salesReturn->return_total) }}</td>
                    </tr>
                    <tr>
                        <td class="info-label">{{ __('Net Sale After Return') }}</td>
                        <td class="info-value">{{ $fmt($netSale) }}</td>
                    </tr>
                    <tr>
                        <td class="info-label">{{ __('Previously Paid') }}</td>
                        <td class="info-value">{{ $fmt($originalSale->amount_paid) }}</td>
                    </tr>
                    <tr>
                        <td class="info-label">{{ __('New Customer Due') }}</td>
                        <td class="info-value">{{ $fmt($salesReturn->new_due) }}</td>
                    </tr>
                </table>
            </div>

            {{-- Refund box --}}
            @if ($salesReturn->refund_amount > 0 && $salesReturn->refund)
                <div class="refund-box">
                    <div class="refund-title">{{ __('Refund Due to Customer') }}</div>
                    <div class="refund-amount">{{ $fmt($salesReturn->refund_amount) }}</div>
                    <table class="info-table" style="margin-top: 6px;">
                        <tr>
                            <td class="info-label">{{ __('Refund No.') }}</td>
                            <td class="info-value">{{ $salesReturn->refund->refund_no }}</td>
                        </tr>
                        <tr>
                            <td class="info-label">{{ __('Refund Method') }}</td>
                            <td class="info-value">{{ ucfirst(strtolower(str_replace('_', ' ', $salesReturn->refund->payment_method))) }}</td>
                        </tr>
                        @if ($salesReturn->refund->reference_no)
                        <tr>
                            <td class="info-label">{{ __('Reference No.') }}</td>
                            <td class="info-value">{{ $salesReturn->refund->reference_no }}</td>
                        </tr>
                        @endif
                    </table>
                </div>
            @else
                <div class="refund-box" style="background: #d1fae5; border-color: #a7f3d0;">
                    <div class="refund-title" style="color: #065f46;">{{ __('No Refund Required') }}</div>
                    <div style="font-size: 10px; color: #065f46;">
                        The return reduces the customer's outstanding balance. No cash refund is due.
                    </div>
                </div>
            @endif

            @if ($salesReturn->notes)
                <div class="info-section">
                    <div class="section-label">{{ __('Notes') }}</div>
                    <div style="font-size: 10px; color: #6b7280; line-height: 1.5;">{{ $salesReturn->notes }}</div>
                </div>
            @endif

            {{-- Signatures --}}
            <table class="signatures">
                <tr>
                    <td class="sig-left">
                        <div class="sig-line">{{ __('Processed By') }}</div>
                    </td>
                    <td class="sig-right">
                        <div class="sig-line">{{ __('Authorized By') }}</div>
                    </td>
                </tr>
            </table>

            <div class="footer">
                This return receipt was generated on {{ $issueDate->format($dateFormat . ' H:i') }}.
                Please retain for your records.
            </div>
        </div>
    </div>
</body>
</html>
