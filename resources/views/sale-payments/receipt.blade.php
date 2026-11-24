<!DOCTYPE html>
<html>
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
    <title>Payment Receipt {{ $payment->payment_no }}</title>
    <style>
        @page { margin: 0; }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'DejaVu Sans', Arial, sans-serif;
            font-size: 11px;
            color: #374151;
            background: #ffffff;
        }
        .page { position: relative; width: 100%; min-height: 297mm; }
        .page-content { position: relative; z-index: 1; padding: 14mm 16mm 18mm; }
        .page-content.with-letterhead { padding-top: 48mm; padding-bottom: 34mm; }
        .letterhead-banner { position: absolute; top: 0; left: 0; width: 100%; height: 297mm; z-index: 0; }
        .letterhead-banner img { width: 100%; height: 297mm; display: block; }
        table { width: 100%; border-collapse: collapse; }

        /* Voucher frame — double border, classic receipt look */
        .voucher { border: 2px solid #111827; }
        .voucher-inner { border: 1px solid #111827; margin: 3px; padding: 20px 24px 24px; }

        /* Company head */
        .co-head { text-align: center; padding-bottom: 10px; border-bottom: 1px solid #9ca3af; }
        .co-logo { height: 42px; display: block; margin: 0 auto 5px; }
        .co-name { font-size: 16px; font-weight: bold; text-transform: uppercase; letter-spacing: 1px; color: #111827; }
        .co-line { font-size: 9.5px; color: #4b5563; margin-top: 2px; }

        /* Title badge */
        .title-bar { text-align: center; margin: 12px 0 14px; }
        .title-badge {
            display: inline-block; border-top: 2px solid #111827; border-bottom: 2px solid #111827;
            padding: 5px 30px; font-size: 14px; font-weight: bold; letter-spacing: 4px;
            text-transform: uppercase; color: #111827;
        }

        /* Bordered meta grid */
        .meta-grid { margin-bottom: 14px; }
        .meta-grid td { border: 1px solid #9ca3af; padding: 6px 10px; vertical-align: top; }
        .meta-label { display: block; font-size: 8px; text-transform: uppercase; letter-spacing: 0.6px; color: #6b7280; margin-bottom: 2px; }
        .meta-value { font-size: 11px; font-weight: bold; color: #111827; }

        /* "Received with thanks" field lines */
        .recv-table td { padding: 7px 0; vertical-align: bottom; font-size: 11px; }
        .recv-label { width: 165px; color: #6b7280; white-space: nowrap; padding-right: 8px; }
        .recv-fill { border-bottom: 1px solid #6b7280; color: #111827; font-weight: 600; padding-left: 4px; padding-bottom: 3px; }
        .recv-fill.italic { font-style: italic; }

        /* Amount block */
        .amount-cell { width: 190px; padding-left: 18px; vertical-align: top; }
        .amount-frame { border: 2px solid #111827; text-align: center; }
        .amount-head { font-size: 8.5px; text-transform: uppercase; letter-spacing: 1px; color: #6b7280; padding: 6px 8px 0; }
        .amount-num { font-size: 19px; font-weight: bold; color: #111827; padding: 4px 8px 8px; white-space: nowrap; }

        /* Payment particulars — neutral grey header, not brand colour */
        .part-label { font-size: 9px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.8px; color: #111827; margin: 12px 0 6px; }
        .part-table thead th {
            background: #f3f4f6; border: 1px solid #9ca3af; color: #111827;
            font-size: 9px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.5px;
            padding: 7px 9px; text-align: left;
        }
        .part-table tbody td { border: 1px solid #9ca3af; padding: 7px 9px; font-size: 10px; color: #374151; vertical-align: top; }
        .part-table th.right, .part-table td.right { text-align: right; }
        .part-table td.strong { font-weight: bold; color: #111827; }

        /* Applied-to strip */
        .applied { margin-top: 12px; border: 1px solid #9ca3af; background: #f9fafb; padding: 8px 12px; font-size: 10px; color: #374151; }
        .applied b { color: #111827; }
        .applied-table td { padding: 1px 0; }
        .applied-table .num { text-align: right; font-weight: 600; white-space: nowrap; padding-left: 14px; }

        .notes { margin-top: 12px; font-size: 9.5px; color: #6b7280; }
        .notes b { color: #111827; }

        /* Signature strip */
        .sign-table { margin-top: 42px; }
        .sign-table td { font-size: 9.5px; color: #374151; vertical-align: bottom; }
        .sign-line { border-top: 1px solid #111827; width: 80%; padding-top: 4px; font-weight: 600; color: #111827; }
        .sign-right .sign-line { margin-left: auto; }
        .sign-mid { text-align: center; }
        .sign-mid .sign-line { margin: 0 auto; }

        .foot { margin-top: 18px; text-align: center; font-size: 8.5px; color: #9ca3af; }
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
        $sale = $payment->sale;
        $customer = $sale?->customer;
        $paymentDate = $payment->payment_date ?: $payment->created_at;
        $issueDate = $payment->created_at ? $payment->created_at->copy()->timezone($timezone) : $paymentDate;
        $methodLabels = [
            'CASH' => 'Cash', 'BANK_TRANSFER' => 'Bank Transfer', 'CHEQUE' => 'Cheque',
            'MOBILE_MONEY' => 'Mobile Money', 'CASH_UNLINKED' => 'Cash',
        ];
        $methodLabel = $methodLabels[$payment->payment_method] ?? $payment->payment_method;
        $isCashMethod = in_array($payment->payment_method, ['CASH', 'CASH_UNLINKED'], true);
        $referenceLabel = $payment->reference_no ?: $payment->payment_no;
        $accountLabel = $payment->paymentAccount?->name
            ?: ($isCashMethod ? 'Cash on Hand' : $methodLabel);
        $companyLine = implode('  ·  ', array_filter([
            $company?->address, $company?->phone ? 'Tel: '.$company->phone : null, $company?->email,
        ]));
        $amountWords = function ($amount) use ($currencyCode) {
            $ones = ['','One','Two','Three','Four','Five','Six','Seven','Eight','Nine','Ten','Eleven','Twelve','Thirteen','Fourteen','Fifteen','Sixteen','Seventeen','Eighteen','Nineteen'];
            $tens = ['','','Twenty','Thirty','Forty','Fifty','Sixty','Seventy','Eighty','Ninety'];
            $convert = function ($n) use (&$convert, $ones, $tens) {
                if ($n < 20) return $ones[$n];
                if ($n < 100) return trim($tens[intdiv($n, 10)] . ' ' . $ones[$n % 10]);
                if ($n < 1000) return trim($ones[intdiv($n, 100)] . ' Hundred ' . $convert($n % 100));
                if ($n < 1000000) return trim($convert(intdiv($n, 1000)) . ' Thousand ' . $convert($n % 1000));
                return trim($convert(intdiv($n, 1000000)) . ' Million ' . $convert($n % 1000000));
            };
            $whole = (int) floor((float) $amount);
            $cents = (int) round(((float) $amount - $whole) * 100);
            $words = trim(($whole > 0 ? $convert($whole) : 'Zero') . ($currencyCode ? ' ' . $currencyCode : ''));
            if ($cents > 0) $words .= ' and ' . $convert($cents) . ' Cents';
            return $words . ' Only';
        };
        $receivedFrom = implode('  ·  ', array_filter([
            $customer?->name ?: 'Walk-in Customer',
            $customer?->phone, $customer?->email,
        ]));
    @endphp

    <div class="page">
        @if($letterheadBase64 ?? null)
            <div class="letterhead-banner">
                <img src="data:{{ $letterheadMime ?? 'image/png' }};base64,{{ $letterheadBase64 }}" alt="Company Letterhead">
            </div>
        @endif

        <div class="page-content{{ ($letterheadBase64 ?? null) ? ' with-letterhead' : '' }}">
            <div class="voucher"><div class="voucher-inner">

                <div class="co-head">
                    @if($logoBase64 ?? null)
                        <img class="co-logo" src="data:{{ $logoMime ?? 'image/png' }};base64,{{ $logoBase64 }}" alt="{{ $company?->name }}">
                    @endif
                    <div class="co-name">{{ $company?->name }}</div>
                    @if($companyLine)
                        <div class="co-line">{{ $companyLine }}</div>
                    @endif
                </div>

                <div class="title-bar"><span class="title-badge">{{ __('Payment Receipt') }}</span></div>

                <table class="meta-grid">
                    <tr>
                        <td style="width: 36%;">
                            <span class="meta-label">{{ __('Receipt No') }}</span>
                            <span class="meta-value">{{ $payment->payment_no }}</span>
                        </td>
                        <td style="width: 32%;">
                            <span class="meta-label">{{ __('Payment Date') }}</span>
                            <span class="meta-value">{{ $paymentDate ? $paymentDate->format($dateFormat) : '—' }}</span>
                        </td>
                        <td style="width: 32%;">
                            <span class="meta-label">{{ __('Issue Date') }}</span>
                            <span class="meta-value">{{ $issueDate ? $issueDate->format($dateFormat . ' H:i') : '—' }}</span>
                        </td>
                    </tr>
                </table>

                <table>
                    <tr>
                        <td style="vertical-align: top;">
                            <table class="recv-table">
                                <tr>
                                    <td class="recv-label">{{ __('Received with thanks from') }}</td>
                                    <td class="recv-fill">{{ $receivedFrom }}</td>
                                </tr>
                                <tr>
                                    <td class="recv-label">{{ __('The sum of') }}</td>
                                    <td class="recv-fill italic">{{ $amountWords($payment->amount) }}</td>
                                </tr>
                                <tr>
                                    <td class="recv-label">{{ __('Being payment towards') }}</td>
                                    <td class="recv-fill">Invoice {{ $sale?->invoice_no ?: '—' }}{{ $sale?->sale_date ? ' dated ' . $sale->sale_date->format($dateFormat) : '' }}</td>
                                </tr>
                            </table>
                        </td>
                        <td class="amount-cell">
                            <div class="amount-frame">
                                <div class="amount-head">{{ __('Amount Received') }}</div>
                                <div class="amount-num">{{ $fmt($payment->amount) }}</div>
                            </div>
                        </td>
                    </tr>
                </table>

                <div class="part-label">{{ __('Payment Particulars') }}</div>
                <table class="part-table">
                    <thead>
                        <tr>
                            <th style="width: 24%;">{{ __('Mode of Payment') }}</th>
                            <th style="width: 26%;">{{ __('Reference') }}</th>
                            <th style="width: 28%;">{{ __('Paid Into') }}</th>
                            <th style="width: 11%;" class="right">{{ __('Tendered') }}</th>
                            <th style="width: 11%;" class="right">{{ __('Change') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td class="strong">{{ $methodLabel }}</td>
                            <td>{{ $referenceLabel }}</td>
                            <td>{{ $accountLabel }}</td>
                            <td class="right">{{ $fmt($payment->tendered_amount ?: $payment->amount) }}</td>
                            <td class="right">{{ $fmt($payment->change_given ?: 0) }}</td>
                        </tr>
                    </tbody>
                </table>

                <div class="applied">
                    <table class="applied-table">
                        <tr>
                            <td>
                                Invoice <b>{{ $sale?->invoice_no ?: '—' }}</b>
                                &nbsp;·&nbsp; Invoice Total <b>{{ $fmt($sale?->grand_total ?? 0) }}</b>
                                &nbsp;·&nbsp; Total Paid <b>{{ $fmt($sale?->amount_paid ?? 0) }}</b>
                                &nbsp;·&nbsp; Balance Due <b>{{ $fmt($sale?->balance_due ?? 0) }}</b>
                            </td>
                            <td class="num">Collected By: <b>{{ $payment->collector?->name ?: '—' }}</b> &nbsp;·&nbsp; Branch: <b>{{ $payment->branch?->name ?: ($sale?->branch?->name ?: '—') }}</b></td>
                        </tr>
                    </table>
                </div>

                @if($payment->notes)
                    <div class="notes"><b>Notes:</b> {{ $payment->notes }}</div>
                @endif

                <table class="sign-table">
                    <tr>
                        <td><div class="sign-line">{{ __('Prepared By') }}</div></td>
                        <td class="sign-mid"><div class="sign-line">{{ $payment->collector?->name ?: ($payment->creator?->name ?: 'Cashier') }}</div></td>
                        <td class="sign-right"><div class="sign-line">{{ __('Customer Signature') }}</div></td>
                    </tr>
                </table>

                <div class="foot">
                    Generated on {{ now($timezone)->format($dateFormat . ' H:i') }} — This is a computer-generated receipt and does not require a physical signature.
                </div>

            </div></div>
        </div>
    </div>
</body>
</html>
