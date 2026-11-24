<!DOCTYPE html>
<html>
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
    <title>Expense {{ $expense->expense_number }}</title>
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
        .expense-title {
            font-size: 24px;
            font-weight: bold;
            color: #1e293b;
            text-align: right;
        }
        .expense-no {
            font-size: 14px;
            color: #6366f1;
            text-align: right;
            margin-top: 4px;
        }
        .expense-meta {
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
        .status-submitted { background: #fef3c7; color: #92400e; }
        .status-pending_approval { background: #fef3c7; color: #92400e; }
        .status-approved { background: #dcfce7; color: #166534; }
        .status-rejected { background: #fee2e2; color: #991b1b; }
        .status-cancelled { background: #fee2e2; color: #991b1b; }
        .payment-unpaid { background: #fee2e2; color: #991b1b; }
        .payment-partially_paid { background: #fef3c7; color: #92400e; }
        .payment-paid { background: #dcfce7; color: #166534; }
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
        .description-section {
            width: 100%;
            margin-bottom: 25px;
            padding: 12px;
            background: #f8fafc;
            border-radius: 6px;
        }
        .description-section h4 {
            font-size: 10px;
            font-weight: bold;
            text-transform: uppercase;
            color: #94a3b8;
            margin-bottom: 6px;
        }
        .description-section p {
            font-size: 12px;
            color: #334155;
            line-height: 1.6;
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
        .totals-table tr.balance-due td {
            font-size: 13px;
            font-weight: bold;
            color: #991b1b;
        }
        .payments-section {
            width: 100%;
            margin-bottom: 25px;
        }
        .payments-table {
            width: 100%;
            border-collapse: collapse;
        }
        .payments-table th {
            background: #f1f5f9;
            color: #475569;
            font-size: 10px;
            font-weight: bold;
            text-transform: uppercase;
            padding: 10px 8px;
            text-align: left;
            border-bottom: 2px solid #e2e8f0;
        }
        .payments-table th.right { text-align: right; }
        .payments-table td {
            padding: 8px;
            font-size: 11px;
            border-bottom: 1px solid #e2e8f0;
            color: #334155;
        }
        .payments-table td.right { text-align: right; }
        .payments-table tr:last-child td {
            border-bottom: none;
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
        .rejection-section {
            margin-top: 20px;
            padding: 12px;
            background: #fee2e2;
            border-left: 3px solid #dc2626;
            border-radius: 4px;
        }
        .rejection-section h4 {
            font-size: 10px;
            font-weight: bold;
            color: #991b1b;
            margin-bottom: 4px;
        }
        .rejection-section p {
            font-size: 10px;
            color: #7f1d1d;
            line-height: 1.5;
        }
        .cancellation-section {
            margin-top: 20px;
            padding: 12px;
            background: #fee2e2;
            border-left: 3px solid #dc2626;
            border-radius: 4px;
        }
        .cancellation-section h4 {
            font-size: 10px;
            font-weight: bold;
            color: #991b1b;
            margin-bottom: 4px;
        }
        .cancellation-section p {
            font-size: 10px;
            color: #7f1d1d;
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
        $fmtMoney = function ($value) use ($precision, $currencyCode) {
            $formatted = number_format((float) $value, (int) $precision, '.', ',');
            return $currencyCode ? $currencyCode . ' ' . $formatted : $formatted;
        };
        $statusClass = 'status-' . strtolower($expense->status);
        $paymentClass = 'payment-' . strtolower($expense->payment_status);
        $paymentMethodLabels = [
            'CASH' => 'Cash',
            'BANK_TRANSFER' => 'Bank Transfer',
            'CHEQUE' => 'Cheque',
            'MOBILE_MONEY' => 'Mobile Money',
            'CARD' => 'Card',
            'OTHER' => 'Other',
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
                    <div class="expense-title">{{ __('EXPENSE') }}</div>
                    <div class="expense-no">{{ $expense->expense_number }}</div>
                    <div class="expense-meta">
                        Expense Date: {{ $expense->expense_date?->format($dateFormat) }}<br>
                        Status: <span class="status-badge {{ $statusClass }}">{{ $expense->status }}</span><br>
                        Payment: <span class="status-badge {{ $paymentClass }}">{{ str_replace('_', ' ', $expense->payment_status) }}</span>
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
                <td class="label">Expense #:</td>
                <td class="value">{{ $expense->expense_number }}</td>
                <td class="label">Expense Date:</td>
                <td class="value">{{ $expense->expense_date?->format($dateFormat) }}</td>
            </tr>
            <tr>
                <td class="label">Category:</td>
                <td class="value">{{ $expense->category?->name ?? $expense->category ?? 'N/A' }}</td>
                <td class="label">Reference #:</td>
                <td class="value">{{ $expense->reference_no ?? 'N/A' }}</td>
            </tr>
            <tr>
                <td class="label">Payee:</td>
                <td class="value">{{ $expense->payee_name ?? ($expense->supplier?->name ?? 'N/A') }}</td>
                <td class="label">Created By:</td>
                <td class="value">{{ $expense->creator?->name ?? 'System' }}</td>
            </tr>
            @if($expense->approver)
            <tr>
                <td class="label">Approved By:</td>
                <td class="value">{{ $expense->approver->name }}</td>
                <td class="label">Approved At:</td>
                <td class="value">{{ $expense->approved_at?->setTimezone($timezone)->format($dateFormat . ' H:i') }}</td>
            </tr>
            @endif
        </table>
    </div>

    <div class="description-section">
        <h4>{{ __('Description') }}</h4>
        <p>{{ $expense->description }}</p>
    </div>

    <div class="totals-section">
        <table class="totals-table">
            <tr class="grand-total">
                <td class="label">{{ __('Expense Amount') }}</td>
                <td class="value">{{ $fmtMoney($expense->amount) }}</td>
            </tr>
            <tr>
                <td class="label">{{ __('Amount Paid') }}</td>
                <td class="value">{{ $fmtMoney($expense->amount_paid) }}</td>
            </tr>
            <tr class="balance-due">
                <td class="label">{{ __('Balance Due') }}</td>
                <td class="value">{{ $fmtMoney($expense->balance_due) }}</td>
            </tr>
        </table>
    </div>

    @if($expense->payments->count() > 0)
    <div class="payments-section">
        <div class="section-label">{{ __('Payment History') }}</div>
        <table class="payments-table">
            <thead>
                <tr>
                    <th style="width: 15%;">Payment #</th>
                    <th style="width: 15%;">{{ __('Date') }}</th>
                    <th style="width: 20%;">{{ __('Method') }}</th>
                    <th style="width: 20%;">{{ __('Reference') }}</th>
                    <th style="width: 30%;" class="right">{{ __('Amount') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach($expense->payments as $payment)
                    <tr>
                        <td>{{ $payment->payment_no }}</td>
                        <td>{{ $payment->payment_date?->format($dateFormat) }}</td>
                        <td>{{ $paymentMethodLabels[$payment->payment_method] ?? $payment->payment_method }}</td>
                        <td>{{ $payment->reference_no ?? 'N/A' }}</td>
                        <td class="right">{{ $fmtMoney($payment->amount) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @endif

    @if($expense->notes)
    <div class="notes-section">
        <h4>{{ __('Notes') }}</h4>
        <p>{{ $expense->notes }}</p>
    </div>
    @endif

    @if($expense->rejection_reason)
    <div class="rejection-section">
        <h4>{{ __('Rejection Reason') }}</h4>
        <p>{{ $expense->rejection_reason }}</p>
    </div>
    @endif

    @if($expense->cancellation_reason)
    <div class="cancellation-section">
        <h4>{{ __('Cancellation Reason') }}</h4>
        <p>{{ $expense->cancellation_reason }}</p>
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
        <p>{{ __('This document records a business expense transaction.') }}</p>
        <p style="margin-top: 4px;">Generated on {{ now($timezone)->format($dateFormat . ' H:i') }}</p>
    </div>
</body>
</html>
