<!DOCTYPE html>
<html>
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
    <title>Receipt {{ $sale->invoice_no }}</title>
    <style>
        /* Roll paper: width from company settings; auto height lets the
           driver feed exactly the content length. */
        @page {
            size: {{ $paperWidth }}mm auto;
            margin: 0;
        }
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        body {
            font-family: 'Courier New', Courier, monospace;
            font-size: 10px;
            line-height: 1.4;
            color: #000;
            background: #fff;
            width: {{ $paperWidth }}mm;
        }
        .receipt {
            width: 100%;
            padding: 5mm 4mm 7mm;
        }
        .receipt.page-break {
            page-break-after: always;
        }
        .center { text-align: center; }
        .right { text-align: right; }
        .bold { font-weight: bold; }
        .logo {
            max-width: {{ $paperWidth === 58 ? '30mm' : '42mm' }};
            max-height: 15mm;
            filter: grayscale(100%);
            /* Block + auto margins: stays centered even when injected into
               the SPA DOM, where Tailwind's preflight forces img{display:block}
               and text-align alone can no longer center it. */
            display: block;
            margin: 0 auto 4px;
        }
        .shop-name {
            font-size: 15px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 1px;
            margin-bottom: 2px;
        }
        .doc-title {
            font-size: 13px;
            font-weight: bold;
            letter-spacing: 3px;
            text-transform: uppercase;
        }
        /* Asterisk rules — the classic receipt divider */
        .stars {
            text-align: center;
            letter-spacing: 2px;
            margin: 4px 0;
            overflow: hidden;
            white-space: nowrap;
        }
        table { width: 100%; border-collapse: collapse; }
        td { vertical-align: top; }
        .meta td { padding: 1px 0; font-size: 9px; }
        .items th {
            font-weight: bold;
            text-align: left;
            padding: 1px 0;
        }
        .items td { padding: 1px 0; }
        .items .sub td {
            font-size: 9px;
            color: #333;
            padding-bottom: 3px;
        }
        .totals td { padding: 1px 0; }
        .totals .label { text-align: left; }
        .totals .value { text-align: right; white-space: nowrap; }
        .grand td {
            font-size: 14px;
            font-weight: bold;
            padding: 3px 0;
        }
        .pay-row td { font-size: 9px; padding: 1px 0; }
        .thanks {
            font-size: 13px;
            font-weight: bold;
            letter-spacing: 2px;
            text-transform: uppercase;
        }
        .barcode {
            display: block;
            margin: 5px auto 1px;
            max-width: 60mm;
        }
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
        $invoiceDate = $sale->sale_date ?: $sale->created_at;
        $saleTime = $sale->created_at ? $sale->created_at->copy()->timezone($timezone) : null;
        $taxAmount = (float) ($sale->tax_total ?? 0) + (float) ($sale->order_tax_amount ?? 0);
        // discount_total folds manual + line-level promo discounts into one
        // number — strip the promo slice back out so the named promo rows
        // below report it exactly once.
        $linePromoTotal = (float) $sale->items->sum('promotion_discount_amount');
        $discountAmount = max(0.0, ((float) ($sale->discount_total ?? 0) - $linePromoTotal))
            + (float) ($sale->invoice_discount_amount ?? 0);
        $shippingAmount = (float) ($sale->shipping_charges ?? 0);
        $amountPaid = (float) ($sale->amount_paid ?? 0);
        $amountDue = (float) ($sale->balance_due ?? 0);
        $totalTendered = (float) ($sale->payments?->sum('tendered_amount') ?? 0);
        $totalChange = (float) ($sale->payments?->sum('change_given') ?? 0);
        $addressLine = trim(implode(', ', array_filter([
            $company?->address, $company?->city, $company?->state, $company?->country,
        ])));
        $stars = str_repeat('* ', 17); // classic receipt divider
        // Non-cash payments carrying a reference render as the classic
        // "Bank card / Approval Code" block at the foot of the receipt.
        $refPayments = $sale->payments->filter(function ($p) {
            return !in_array($p->payment_method, ['CASH', 'CASH_UNLINKED'], true)
                && trim((string) $p->reference_no) !== '';
        });
    @endphp

    @for($copy = 0; $copy < $copies; $copy++)
    <div class="receipt{{ $copy < $copies - 1 ? ' page-break' : '' }}">
        <div class="center">
            @if($showLogo && ($logoBase64 ?? null))
                <img class="logo" src="data:{{ $logoMime ?? 'image/png' }};base64,{{ $logoBase64 }}" alt="">
            @endif
            <div class="shop-name">{{ $company?->name ?? 'Receipt' }}</div>
            @if($addressLine)
                <div>Address: {{ $addressLine }}</div>
            @endif
            @if($company?->phone)
                <div>Telp. {{ $company->phone }}</div>
            @endif
            @if($company?->tax_number)
                <div>Tax No: {{ $company->tax_number }}</div>
            @endif
            @if($headerNote !== '')
                <div class="bold">{{ $headerNote }}</div>
            @endif
            @if($copy > 0)
                <div class="bold">** COPY {{ $copy + 1 }} **</div>
            @endif
        </div>

        <div class="stars">{{ $stars }}</div>
        <div class="center doc-title">{{ __('Cash Receipt') }}</div>
        <div class="stars">{{ $stars }}</div>

        <table class="meta">
            <tr>
                <td>Receipt: {{ $sale->invoice_no }}</td>
                <td class="right">
                    {{ $invoiceDate ? $invoiceDate->format($dateFormat) : '—' }}{{ $saleTime ? ' ' . $saleTime->format('H:i') : '' }}
                </td>
            </tr>
            @if($sale->branch?->name)
            <tr>
                <td>{{ __('Branch') }}</td>
                <td class="right">{{ $sale->branch->name }}</td>
            </tr>
            @endif
            @if($showCustomer && $sale->customer)
            <tr>
                <td>{{ __('Customer') }}</td>
                <td class="right">{{ $sale->customer->name }}{{ $sale->customer->phone ? ' · ' . $sale->customer->phone : '' }}</td>
            </tr>
            @endif
            @if($showCashier && ($sale->salesPerson?->name || $sale->creator?->name))
            <tr>
                <td>{{ __('Served by') }}</td>
                <td class="right">{{ $sale->salesPerson?->name ?? $sale->creator?->name }}</td>
            </tr>
            @endif
        </table>

        <div class="stars">{{ $stars }}</div>

        <table class="items">
            <tr>
                <th>{{ __('Description') }}</th>
                <th class="right">{{ __('Price') }}</th>
            </tr>
            @foreach($sale->items as $item)
                <tr>
                    <td class="bold">{{ $item->product?->name ?? 'Item' }}</td>
                    <td class="right">{{ $fmt($item->line_total) }}</td>
                </tr>
                <tr class="sub">
                    <td colspan="2">
                        {{ $fmtNum($item->quantity) }} x {{ $fmt($item->unit_price) }}
                        @if((float) $item->discount_amount > 0)
                            · disc -{{ $fmt($item->discount_amount) }}
                        @endif
                        @if($item->batch?->batch_number)
                            · batch {{ $item->batch->batch_number }}
                        @endif
                    </td>
                </tr>
            @endforeach
        </table>

        <div class="stars">{{ $stars }}</div>

        <table class="totals">
            @if($discountAmount > 0)
            <tr>
                <td class="label">{{ __('Discount') }}</td>
                <td class="value">-{{ $fmt($discountAmount) }}</td>
            </tr>
            @endif
            @foreach($promoRows ?? [] as $promo)
            <tr>
                <td class="label">Promo: {{ $promo->label }}{{ $promo->code ? ' (' . $promo->code . ')' : '' }}</td>
                <td class="value">-{{ $fmt($promo->amount) }}</td>
            </tr>
            @endforeach
            @if((float) ($sale->loyalty_discount_amount ?? 0) > 0)
            <tr>
                <td class="label">{{ __('Points Redeemed') }}</td>
                <td class="value">-{{ $fmt($sale->loyalty_discount_amount) }}</td>
            </tr>
            @endif
            @if($shippingAmount > 0)
            <tr>
                <td class="label">{{ __('Shipping') }}</td>
                <td class="value">{{ $fmt($shippingAmount) }}</td>
            </tr>
            @endif
            @if($taxAmount > 0)
                @if($showTaxBreakdown && (float) ($sale->order_tax_rate ?? 0) > 0)
                <tr>
                    <td class="label">Tax {{ rtrim(rtrim(number_format((float) $sale->order_tax_rate, 2), '0'), '.') }}%</td>
                    <td class="value">{{ $fmt($sale->order_tax_amount) }}</td>
                </tr>
                @if((float) ($sale->tax_total ?? 0) > 0)
                <tr>
                    <td class="label">{{ __('Item Tax') }}</td>
                    <td class="value">{{ $fmt($sale->tax_total) }}</td>
                </tr>
                @endif
                @else
                <tr>
                    <td class="label">Tax</td>
                    <td class="value">{{ $fmt($taxAmount) }}</td>
                </tr>
                @endif
            @endif
            <tr class="grand">
                <td class="label">{{ __('Total') }}</td>
                <td class="value">{{ $fmt($sale->grand_total) }}</td>
            </tr>
        </table>

        <table class="totals">
            @foreach($sale->payments as $payment)
            <tr class="pay-row">
                <td class="label">{{ ucfirst(strtolower(str_replace('_', ' ', $payment->payment_method ?? 'Payment'))) }}</td>
                <td class="value">{{ $fmt($payment->amount) }}</td>
            </tr>
            @endforeach
            <tr>
                <td class="label">{{ __('Paid') }}</td>
                <td class="value">{{ $fmt($amountPaid) }}</td>
            </tr>
            @if($totalChange > 0)
            <tr>
                <td class="label">{{ __('Tendered') }}</td>
                <td class="value">{{ $fmt($totalTendered > 0 ? $totalTendered : $amountPaid + $totalChange) }}</td>
            </tr>
            <tr>
                <td class="label bold">{{ __('Change') }}</td>
                <td class="value bold">{{ $fmt($totalChange) }}</td>
            </tr>
            @endif
            @if($showDueBalance && $amountDue > 0)
            <tr>
                <td class="label bold">{{ __('Balance Due') }}</td>
                <td class="value bold">{{ $fmt($amountDue) }}</td>
            </tr>
            @endif
        </table>

        <div class="stars">{{ $stars }}</div>

        @if($refPayments->isNotEmpty())
            <table class="totals">
                @foreach($refPayments as $p)
                <tr class="pay-row">
                    <td class="label">{{ $p->payment_method === 'BANK_TRANSFER' ? 'Bank card' : ucfirst(strtolower(str_replace('_', ' ', $p->payment_method))) }}</td>
                    <td class="value">--- --- --- {{ substr(preg_replace('/\D/', '', $p->reference_no) ?: $p->reference_no, -4) }}</td>
                </tr>
                <tr class="pay-row">
                    <td class="label">{{ __('Approval Code') }}</td>
                    <td class="value">#{{ $p->reference_no }}</td>
                </tr>
                @endforeach
            </table>
            <div class="stars">{{ $stars }}</div>
        @endif

        @if((int) ($sale->loyalty_points_earned ?? 0) > 0 || (int) ($sale->loyalty_points_redeemed ?? 0) > 0 || $loyaltyBalance !== null)
            <table class="totals">
                @if((int) ($sale->loyalty_points_earned ?? 0) > 0)
                <tr>
                    <td class="label">{{ __('Points Earned') }}</td>
                    <td class="value">+{{ number_format((int) $sale->loyalty_points_earned) }}</td>
                </tr>
                @endif
                @if((int) ($sale->loyalty_points_redeemed ?? 0) > 0)
                <tr>
                    <td class="label">{{ __('Points Used') }}</td>
                    <td class="value">-{{ number_format((int) $sale->loyalty_points_redeemed) }}</td>
                </tr>
                @endif
                @if($loyaltyBalance !== null)
                <tr>
                    <td class="label">{{ __('Points Balance') }}</td>
                    <td class="value">{{ number_format((int) $loyaltyBalance) }}</td>
                </tr>
                @endif
            </table>
            <div class="stars">{{ $stars }}</div>
        @endif

        <div class="center">
            <div class="thanks">Thank You!</div>
            @if($footerText !== '')
                <div>{{ $footerText }}</div>
            @endif
            @if($sale->status === 'DRAFT')
                <div class="bold">** DRAFT — NOT A VALID RECEIPT **</div>
            @endif
        </div>

        @if($barcodeDataUri)
            <div class="center">
                <img class="barcode" src="{{ $barcodeDataUri }}" alt="{{ $sale->invoice_no }}">
                <div>{{ $sale->invoice_no }}</div>
            </div>
        @endif
    </div>
    @endfor
</body>
</html>
