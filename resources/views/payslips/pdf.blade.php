<!DOCTYPE html>
<html>
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
    <title>Payslip {{ $payslip->payslip_number }}</title>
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
            padding: 0;
        }
        .header-left {
            width: 40%;
        }
        .header-center {
            width: 30%;
            text-align: center;
            vertical-align: middle;
        }
        .header-right {
            width: 30%;
            text-align: right;
            vertical-align: middle;
        }
        .payslip-title {
            font-size: 26px;
            font-weight: bold;
            color: #0f172a;
        }
        .payslip-number {
            font-size: 12px;
            color: #64748b;
            margin-top: 5px;
        }
        .company-name {
            font-size: 16px;
            font-weight: bold;
            color: #0f172a;
            margin-bottom: 5px;
        }
        .company-info {
            font-size: 10px;
            color: #64748b;
            line-height: 1.5;
        }
        .logo {
            max-width: 100px;
            max-height: 60px;
        }
        .info-section {
            margin-bottom: 15px;
        }
        .info-table {
            width: 100%;
            border-collapse: collapse;
        }
        .info-table td {
            padding: 3px 0;
            font-size: 11px;
            vertical-align: top;
        }
        .info-label {
            color: #64748b;
            width: 120px;
        }
        .info-value {
            font-weight: 600;
            color: #0f172a;
        }
        .currency-section {
            width: 48%;
            display: inline-block;
            vertical-align: top;
            margin-bottom: 20px;
        }
        .currency-section:nth-child(odd) {
            margin-right: 2%;
        }
        .section-title {
            font-size: 14px;
            font-weight: bold;
            color: #0f172a;
            margin-bottom: 10px;
            padding-bottom: 5px;
            border-bottom: 1px solid #e2e8f0;
        }
        .details-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 15px;
        }
        .details-table th {
            background: #f1f5f9;
            padding: 8px 10px;
            text-align: left;
            font-size: 10px;
            font-weight: 600;
            color: #475569;
            border-bottom: 2px solid #e2e8f0;
            text-transform: uppercase;
        }
        .details-table th.right {
            text-align: right;
        }
        .details-table td {
            padding: 8px 10px;
            border-bottom: 1px solid #e2e8f0;
            font-size: 11px;
        }
        .details-table td.right {
            text-align: right;
        }
        .details-table .total {
            font-weight: bold;
            border-top: 2px solid #cbd5e1;
        }
        .net-pay {
            margin-top: 15px;
            padding: 12px 10px;
            background: #f8fafc;
            border: 2px solid #00b4a0;
            border-radius: 6px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .net-pay-label {
            font-size: 13px;
            font-weight: bold;
            color: #0f172a;
        }
        .net-pay-value {
            font-size: 16px;
            font-weight: bold;
            color: #00b4a0;
        }
        .summary-footer {
            margin-top: 40px;
            padding-top: 15px;
            border-top: 1px solid #e2e8f0;
            font-size: 10px;
            color: #94a3b8;
            text-align: center;
        }
        .signatures {
            margin-top: 40px;
            width: 100%;
            page-break-inside: avoid;
        }
        .signatures-table {
            width: 100%;
            border-collapse: collapse;
        }
        .signatures-table td {
            width: 50%;
            vertical-align: top;
            padding: 0 20px;
        }
        .signature-box {
            border-top: 1px solid #1e293b;
            padding-top: 8px;
            margin-top: 60px;
            font-size: 12px;
            font-weight: 600;
            color: #0f172a;
        }
        .signature-title {
            font-size: 11px;
            font-weight: bold;
            color: #475569;
            margin-bottom: 40px;
        }
        .notes {
            margin-top: 20px;
            padding: 10px;
            background: #f8fafc;
            border-radius: 6px;
            font-size: 10px;
            color: #64748b;
        }
        .page-break {
            page-break-after: always;
        }
    </style>
</head>
<body>
    <div class="header">
        <table class="header-table">
            <tr>
                <td class="header-left">
                    <div class="payslip-title">{{ __('Payslip') }}</div>
                    <div class="payslip-number">#{{ $payslip->payslip_number }}</div>
                </td>
                <td class="header-center">
                    @if($logoBase64)
                        <img src="data:{{ $logoMime ?? 'image/png' }};base64,{{ $logoBase64 }}" alt="Company Logo" class="logo">
                    @else
                        <div style="width: 80px; height: 40px; background: #e2e8f0; border-radius: 4px; display: inline-flex; align-items: center; justify-content: center; color: #94a3b8; font-size: 9px;">{{ __('LOGO') }}</div>
                    @endif
                </td>
                <td class="header-right">
                    @if($company)
                        <div class="company-name">{{ $company->name }}</div>
                        <div class="company-info">
                            @if($company->address){{ $company->address }}<br>@endif
                            @if($company->city || $company->state || $company->country)
                                {{ trim(($company->city ? $company->city . ', ' : '') . ($company->state ? $company->state . ', ' : '') . ($company->country ?? ''), ', ') }}<br>
                            @endif
                            @if($company->phone)Phone: {{ $company->phone }}<br>@endif
                            @if($company->email)Email: {{ $company->email }}@endif
                        </div>
                    @else
                        <div class="company-name">{{ config('app.name') }}</div>
                    @endif
                </td>
            </tr>
        </table>
    </div>

    <div class="info-section">
        <table class="info-table">
            <tr>
                <td>
                    <table class="info-table">
                        <tr>
                            <td class="info-label">{{ __('Employee Name') }}</td>
                            <td class="info-value">{{ $payslip->employee->name }}</td>
                        </tr>
                        <tr>
                            <td class="info-label">Employee #</td>
                            <td class="info-value">{{ $payslip->employee->employee_number }}</td>
                        </tr>
                        <tr>
                            <td class="info-label">{{ __('Department') }}</td>
                            <td class="info-value">{{ $payslip->employee->department->name ?? '-' }}</td>
                        </tr>
                        <tr>
                            <td class="info-label">{{ __('Job Title') }}</td>
                            <td class="info-value">{{ $payslip->employee->job_title ?? '-' }}</td>
                        </tr>
                    </table>
                </td>
                <td>
                    <table class="info-table" style="margin-left: auto;">
                        <tr>
                            <td class="info-label">{{ __('Payroll Period') }}</td>
                            <td class="info-value">{{ $payslip->payrollPeriod->name ?? '-' }}</td>
                        </tr>
                        <tr>
                            <td class="info-label">{{ __('Pay Date') }}</td>
                            <td class="info-value">{{ $payslip->pay_date ?? '-' }}</td>
                        </tr>
                        <tr>
                            <td class="info-label">{{ __('Payment Method') }}</td>
                            <td class="info-value" style="text-transform: capitalize;">{{ str_replace('_', ' ', $payslip->payment_method) }}</td>
                        </tr>
                        <tr>
                            <td class="info-label">{{ __('Status') }}</td>
                            <td class="info-value" style="text-transform: capitalize;">{{ $payslip->status }}</td>
                        </tr>
                    </table>
                </td>
            </tr>
        </table>
    </div>

    @php
        $precision = $company ? ($company->default_currency_precision ?? 2) : 2;
        $cur1 = $payslip->currency_code;
        $cur2 = $payslip->currency_code_2;
        $hasCur2 = !!$cur2;

        $allowances1 = $payslip->items->where('type', 'allowance')->where('currency_code', $cur1);
        $deductions1 = $payslip->items->where('type', 'deduction')->where('currency_code', $cur1);

        if ($hasCur2) {
            $allowances2 = $payslip->items->where('type', 'allowance')->where('currency_code', $cur2);
            $deductions2 = $payslip->items->where('type', 'deduction')->where('currency_code', $cur2);
        }
    @endphp

    <div class="currency-section">
        <div class="section-title">Salary in {{ $cur1 }}</div>

        <table class="details-table">
            <thead>
                <tr>
                    <th>Earnings ({{ $cur1 }})</th>
                    <th class="right">{{ __('Amount') }}</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>{{ __('Basic Salary') }}</td>
                    <td class="right">{{ number_format($payslip->basic_salary, $precision) }} {{ $cur1 }}</td>
                </tr>
                <tr class="total">
                    <td>Gross Pay ({{ $cur1 }})</td>
                    <td class="right">{{ number_format($payslip->gross_pay, $precision) }} {{ $cur1 }}</td>
                </tr>
            </tbody>
        </table>

        <table class="details-table">
            <thead>
                <tr>
                    <th>Allowances ({{ $cur1 }})</th>
                    <th class="right">{{ __('Amount') }}</th>
                </tr>
            </thead>
            <tbody>
                @if($allowances1->isEmpty())
                    <tr><td colspan="2" style="text-align: center; color: #94a3b8;">{{ __('No allowances') }}</td></tr>
                @endif
                @foreach($allowances1 as $item)
                    <tr>
                        <td>{{ $item->name }}</td>
                        <td class="right">{{ number_format($item->amount, $precision) }} {{ $cur1 }}</td>
                    </tr>
                @endforeach
                <tr class="total">
                    <td>Total Allowances ({{ $cur1 }})</td>
                    <td class="right">{{ number_format($payslip->total_allowances, $precision) }} {{ $cur1 }}</td>
                </tr>
            </tbody>
        </table>

        <table class="details-table">
            <thead>
                <tr>
                    <th>Deductions ({{ $cur1 }})</th>
                    <th class="right">{{ __('Amount') }}</th>
                </tr>
            </thead>
            <tbody>
                @if($deductions1->isEmpty())
                    <tr><td colspan="2" style="text-align: center; color: #94a3b8;">{{ __('No deductions') }}</td></tr>
                @endif
                @foreach($deductions1 as $item)
                    <tr>
                        <td>{{ $item->name }}</td>
                        <td class="right">{{ number_format($item->amount, $precision) }} {{ $cur1 }}</td>
                    </tr>
                @endforeach
                <tr>
                    <td>Tax</td>
                    <td class="right">{{ number_format($payslip->tax_amount, $precision) }} {{ $cur1 }}</td>
                </tr>
                <tr class="total">
                    <td>Total Deductions ({{ $cur1 }})</td>
                    <td class="right">{{ number_format($payslip->total_deductions + $payslip->tax_amount, $precision) }} {{ $cur1 }}</td>
                </tr>
            </tbody>
        </table>

        <div class="net-pay">
            <span class="net-pay-label">Net Pay ({{ $cur1 }})</span>
            <span class="net-pay-value">{{ number_format($payslip->net_pay, $precision) }} {{ $cur1 }}</span>
        </div>
    </div>

    @if($hasCur2)
        <div class="currency-section">
            <div class="section-title">Salary in {{ $cur2 }}</div>

            <table class="details-table">
                <thead>
                    <tr>
                        <th>Earnings ({{ $cur2 }})</th>
                        <th class="right">{{ __('Amount') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td>{{ __('Basic Salary') }}</td>
                        <td class="right">{{ number_format($payslip->basic_salary_2, $precision) }} {{ $cur2 }}</td>
                    </tr>
                    <tr class="total">
                        <td>Gross Pay ({{ $cur2 }})</td>
                        <td class="right">{{ number_format($payslip->gross_pay_2, $precision) }} {{ $cur2 }}</td>
                    </tr>
                </tbody>
            </table>

            <table class="details-table">
                <thead>
                    <tr>
                        <th>Allowances ({{ $cur2 }})</th>
                        <th class="right">{{ __('Amount') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @if($allowances2->isEmpty())
                        <tr><td colspan="2" style="text-align: center; color: #94a3b8;">{{ __('No allowances') }}</td></tr>
                    @endif
                    @foreach($allowances2 as $item)
                        <tr>
                            <td>{{ $item->name }}</td>
                            <td class="right">{{ number_format($item->amount, $precision) }} {{ $cur2 }}</td>
                        </tr>
                    @endforeach
                    <tr class="total">
                        <td>Total Allowances ({{ $cur2 }})</td>
                        <td class="right">{{ number_format($payslip->total_allowances_2, $precision) }} {{ $cur2 }}</td>
                    </tr>
                </tbody>
            </table>

            <table class="details-table">
                <thead>
                    <tr>
                        <th>Deductions ({{ $cur2 }})</th>
                        <th class="right">{{ __('Amount') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @if($deductions2->isEmpty())
                        <tr><td colspan="2" style="text-align: center; color: #94a3b8;">{{ __('No deductions') }}</td></tr>
                    @endif
                    @foreach($deductions2 as $item)
                        <tr>
                            <td>{{ $item->name }}</td>
                            <td class="right">{{ number_format($item->amount, $precision) }} {{ $cur2 }}</td>
                        </tr>
                    @endforeach
                    <tr>
                        <td>Tax</td>
                        <td class="right">{{ number_format($payslip->tax_amount_2, $precision) }} {{ $cur2 }}</td>
                    </tr>
                    <tr class="total">
                        <td>Total Deductions ({{ $cur2 }})</td>
                        <td class="right">{{ number_format($payslip->total_deductions_2 + $payslip->tax_amount_2, $precision) }} {{ $cur2 }}</td>
                    </tr>
                </tbody>
            </table>

            <div class="net-pay">
                <span class="net-pay-label">Net Pay ({{ $cur2 }})</span>
                <span class="net-pay-value">{{ number_format($payslip->net_pay_2, $precision) }} {{ $cur2 }}</span>
            </div>
        </div>
    @endif

    @if($payslip->notes)
        <div class="notes">
            <strong>Notes:</strong> {{ $payslip->notes }}
        </div>
    @endif

    <div class="signatures">
        <table class="signatures-table">
            <tr>
                <td>
                    <div class="signature-title">{{ __('Accountant / Authorized Signatory') }}</div>
                    <div class="signature-box">Name: _________________________</div>
                    <div style="font-size: 10px; color: #64748b; margin-top: 4px;">{{ __('Signature & Date') }}</div>
                </td>
                <td style="text-align: right;">
                    <div class="signature-title">{{ __('Employee') }}</div>
                    <div class="signature-box" style="text-align: right;">Name: _________________________</div>
                    <div style="font-size: 10px; color: #64748b; margin-top: 4px; text-align: right;">{{ __('Signature & Date') }}</div>
                </td>
            </tr>
        </table>
    </div>

    <div class="summary-footer">
        Generated: {{ $payslip->generated_at }} | Payslip #: {{ $payslip->payslip_number }} | Payment Method: {{ str_replace('_', ' ', $payslip->payment_method) }}
    </div>
</body>
</html>
