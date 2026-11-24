<!DOCTYPE html>
<html>
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
    <title>Customer Statement - {{ $customer->name }}</title>
    <style>
        @page {
            size: A4;
            margin: 14mm 16mm;
        }
        /* NB: no margin in the universal reset — dompdf applies `*` to the
           page box too, which would silently nullify the @page margin. */
        * { padding: 0; box-sizing: border-box; }
        body {
            margin: 0;
            font-family: 'DejaVu Sans', Arial, sans-serif;
            font-size: 10px;
            color: #1e293b;
            line-height: 1.4;
        }

        /* ==================== HEADER ==================== */
        table.header-table {
            width: 100%;
            border-collapse: collapse;
            border-bottom: 2px solid #4f46e5;
            padding-bottom: 5mm;
            margin-bottom: 5mm;
        }
        table.header-table > tr > td { vertical-align: top; padding: 0; }
        td.header-left { width: 60%; text-align: left; }
        td.header-right { width: 40%; text-align: right; }

        .logo-img { height: 14mm; max-width: 40mm; margin-bottom: 2mm; }
        .company-name {
            font-size: 16px;
            font-weight: bold;
            color: #1e293b;
            line-height: 1.3;
            margin-bottom: 1mm;
        }
        .company-detail {
            font-size: 8.5px;
            color: #64748b;
            line-height: 1.6;
        }

        .doc-title {
            font-size: 20px;
            font-weight: bold;
            text-transform: uppercase;
            color: #1e293b;
            letter-spacing: 1px;
            line-height: 1.2;
        }
        .doc-subtitle {
            font-size: 9px;
            color: #64748b;
            margin-top: 1.5mm;
        }
        .doc-period {
            font-size: 8.5px;
            color: #94a3b8;
            margin-top: 0.5mm;
        }

        /* ==================== INFO CARDS ==================== */
        table.info-table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 3mm 0;
            margin-bottom: 5mm;
        }
        table.info-table > tr > td { vertical-align: top; width: 50%; }

        .card {
            border: 1px solid #e2e8f0;
            border-radius: 3px;
        }
        .card-header {
            font-size: 9px;
            font-weight: bold;
            padding: 3px 8px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            border-radius: 3px 3px 0 0;
        }
        .card-header.customer { background: #f1f5f9; color: #475569; border-bottom: 1px solid #e2e8f0; }
        .card-header.summary  { background: #4f46e5; color: #fff; }
        .card-body { padding: 5px 8px; }

        .customer-name { font-size: 11px; font-weight: bold; color: #1e293b; margin-bottom: 1mm; }
        .customer-line { font-size: 8.5px; color: #64748b; line-height: 1.6; }

        table.summary-inner { width: 100%; border-collapse: collapse; }
        table.summary-inner td { padding: 1.5px 0; font-size: 8.5px; color: #64748b; vertical-align: top; }
        table.summary-inner td.label { text-align: left; }
        table.summary-inner td.value { text-align: right; color: #334155; white-space: nowrap; }
        table.summary-inner tr.big td { padding: 3px 0 4px; font-size: 10px; font-weight: bold; color: #1e293b; }
        table.summary-inner tr.big td.value { font-size: 13px; color: #4f46e5; }
        .summary-divider { border-top: 1px solid #f1f5f9; margin: 3px 0; }
        .summary-note { font-size: 7.5px; color: #94a3b8; text-align: right; margin-top: 3px; font-style: italic; }

        /* ==================== LEDGER TABLE ==================== */
        .table-section-title {
            font-size: 10px;
            font-weight: bold;
            text-transform: uppercase;
            color: #475569;
            letter-spacing: 0.5px;
            margin-bottom: 2mm;
            padding-bottom: 1mm;
            border-bottom: 1px solid #e2e8f0;
        }

        table.ledger-table {
            width: 100%;
            border-collapse: collapse;
        }
        table.ledger-table thead th {
            text-align: left;
            font-size: 8.5px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 0.3px;
            color: #fff;
            background: #334155;
            padding: 5px 6px;
            border-right: 1px solid #475569;
        }
        table.ledger-table thead th:last-child { border-right: 0; }
        table.ledger-table thead th.num { text-align: right; }

        table.ledger-table tbody td {
            font-size: 8.5px;
            padding: 4px 6px;
            vertical-align: top;
            border-bottom: 1px solid #f1f5f9;
            color: #334155;
        }
        table.ledger-table tbody td.num { text-align: right; white-space: nowrap; }
        table.ledger-table tbody td.ref { font-weight: bold; color: #4f46e5; }
        table.ledger-table tbody td.balance { font-weight: bold; color: #1e293b; }
        table.ledger-table tbody tr:nth-child(even) td { background: #f8fafc; }

        table.ledger-table tbody tr.opening td {
            font-style: italic;
            color: #64748b;
            background: #fefce8;
        }

        table.ledger-table tbody tr.totals td {
            border-top: 2px solid #334155;
            border-bottom: 2px solid #334155;
            font-weight: bold;
            font-size: 9px;
            color: #1e293b;
            padding-top: 5px;
            padding-bottom: 5px;
            background: #f1f5f9;
        }

        /* ==================== SIGNATURE ==================== */
        table.signature-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 15mm;
        }
        table.signature-table > tr > td { width: 50%; vertical-align: bottom; padding: 0; }
        .signature-line { border-top: 1px solid #94a3b8; width: 60mm; margin-bottom: 1mm; }
        .signature-label { font-size: 8px; color: #64748b; }
        td.signature-right { text-align: right; }
        td.signature-right .signature-line { margin-left: auto; }

        /* ==================== FOOTER ==================== */
        .doc-footer {
            margin-top: 8mm;
            border-top: 1px solid #e2e8f0;
            padding-top: 2mm;
        }
        table.footer-table { width: 100%; border-collapse: collapse; }
        table.footer-table > tr > td { font-size: 7.5px; color: #94a3b8; vertical-align: top; padding: 0; }
        td.footer-left { width: 70%; text-align: left; }
        td.footer-right { width: 30%; text-align: right; }
    </style>
</head>
<body>
    @php
        $dateFormat = $company?->date_format ?: 'd/m/Y';
        $fmtDate = function ($value) use ($dateFormat) {
            if (!$value) return '';
            try { return \Carbon\Carbon::parse($value)->format($dateFormat); } catch (\Throwable $e) { return $value; }
        };
        $fmtNum = function ($value) use ($precision) {
            $value = (float) $value;
            if ($value == 0) return '';
            return number_format($value, $precision, '.', ',');
        };
        $fmtMoney = function ($value) use ($precision, $currencyCode) {
            $value = (float) $value;
            $formatted = number_format(abs($value), $precision, '.', ',');
            return ($value < 0 ? '-' : '') . ($currencyCode ? $currencyCode . ' ' : '') . $formatted;
        };
        $companyAddress = collect([$company?->address, $company?->city, $company?->state, $company?->country])->filter()->implode(', ');
        $customerAddress = collect([$customer->address, $customer->city, $customer->state, $customer->country])->filter()->implode(', ');
        $logoUrl = $company?->logo_path ?: null;
        $statementDate = \Carbon\Carbon::now()->format($dateFormat);
        $periodText = ($dateFrom ? $fmtDate($dateFrom) : 'Beginning') . ' - ' . ($dateTo ? $fmtDate($dateTo) : $statementDate);
    @endphp

    {{-- ==================== HEADER ==================== --}}
    <table class="header-table">
        <tr>
            <td class="header-left">
                @if($logoUrl)
                    <div><img src="{{ $logoUrl }}" alt="Logo" class="logo-img" /></div>
                @endif
                <div class="company-name">{{ strtoupper($company?->name ?? 'COMPANY') }}</div>
                @if($company?->email)<div class="company-detail">{{ $company->email }}</div>@endif
                @if($company?->phone)<div class="company-detail">{{ $company->phone }}</div>@endif
                @if($companyAddress)<div class="company-detail">{{ $companyAddress }}</div>@endif
                @if($company?->registration_number)<div class="company-detail">Reg: {{ $company->registration_number }}</div>@endif
            </td>
            <td class="header-right">
                <div class="doc-title">{{ __('Customer') }}<br />{{ __('Statement') }}</div>
                <div class="doc-subtitle">Statement Date: {{ $statementDate }}</div>
                <div class="doc-period">Period: {{ $periodText }}</div>
                <div class="doc-period">Customer ID: {{ $customer->code }}</div>
            </td>
        </tr>
    </table>

    {{-- ==================== INFO CARDS ==================== --}}
    <table class="info-table">
        <tr>
            {{-- Customer Details --}}
            <td>
                <div class="card">
                    <div class="card-header customer">{{ __('Customer Details') }}</div>
                    <div class="card-body">
                        <div class="customer-name">{{ $customer->name }}</div>
                        @if($customer->phone)<div class="customer-line">Phone: {{ $customer->phone }}</div>@endif
                        @if($customer->email)<div class="customer-line">Email: {{ $customer->email }}</div>@endif
                        @if($customerAddress)<div class="customer-line">Address: {{ $customerAddress }}</div>@endif
                    </div>
                </div>
            </td>
            {{-- Account Summary --}}
            <td>
                <div class="card">
                    <div class="card-header summary">{{ __('Account Summary') }}</div>
                    <div class="card-body">
                        <table class="summary-inner">
                            <tr class="big">
                                <td class="label">{{ __('Balance Due') }}</td>
                                <td class="value">{{ $fmtMoney($balanceDue) }}</td>
                            </tr>
                        </table>
                        <div class="summary-divider"></div>
                        <table class="summary-inner">
                            <tr>
                                <td class="label">{{ __('Opening Balance') }}</td>
                                <td class="value">{{ $fmtMoney($openingBalance) }}</td>
                            </tr>
                            <tr>
                                <td class="label">{{ __('Total Invoice') }}</td>
                                <td class="value">{{ $fmtMoney($totalInvoiceAmount) }}</td>
                            </tr>
                            <tr>
                                <td class="label">{{ __('Total Paid') }}</td>
                                <td class="value">{{ $fmtMoney($totalPaidAmount) }}</td>
                            </tr>
                            <tr>
                                <td class="label">{{ __('Advance Balance') }}</td>
                                <td class="value">{{ $fmtMoney($advanceBalance) }}</td>
                            </tr>
                        </table>
                        <div class="summary-divider"></div>
                        <div class="summary-note">Make all checks payable to {{ $company?->name ?? 'the company' }}</div>
                    </div>
                </div>
            </td>
        </tr>
    </table>

    {{-- ==================== LEDGER TABLE ==================== --}}
    <div class="table-section-title">{{ __('Account Activity') }}</div>

    <table class="ledger-table">
        <thead>
            <tr>
                <th style="width: 10%;">{{ __('Date') }}</th>
                <th style="width: 13%;">{{ __('Reference') }}</th>
                <th style="width: 17%;">{{ __('For A/C (Split)') }}</th>
                <th style="width: 22%;">{{ __('Description') }}</th>
                <th class="num" style="width: 12%;">{{ __('Debit') }}</th>
                <th class="num" style="width: 12%;">{{ __('Credit') }}</th>
                <th class="num" style="width: 14%;">{{ __('Balance') }}</th>
            </tr>
        </thead>
        <tbody>
            @if($openingBalance != 0)
                <tr class="opening">
                    <td></td>
                    <td></td>
                    <td></td>
                    <td>{{ __('Opening Balance') }}</td>
                    <td class="num"></td>
                    <td class="num"></td>
                    <td class="num">{{ $fmtNum($openingBalance) }}</td>
                </tr>
            @endif
            @foreach($entries as $entry)
                <tr>
                    <td>{{ $fmtDate($entry['date']) }}</td>
                    <td class="ref">{{ $entry['reference'] }}</td>
                    <td>{{ $entry['for_account'] }}</td>
                    <td>{{ $entry['description'] }}</td>
                    <td class="num">{{ $fmtNum($entry['debit']) }}</td>
                    <td class="num">{{ $fmtNum($entry['credit']) }}</td>
                    <td class="num balance">{{ $fmtNum($entry['balance']) }}</td>
                </tr>
            @endforeach
            <tr class="totals">
                <td colspan="4" style="text-align: right; padding-right: 8px;">{{ __('TOTALS') }}</td>
                <td class="num">{{ $fmtNum($totalDebit) }}</td>
                <td class="num">{{ $fmtNum($totalCredit) }}</td>
                <td class="num">{{ $fmtNum($closingBalance) }}</td>
            </tr>
        </tbody>
    </table>

    {{-- ==================== SIGNATURE BLOCK ==================== --}}
    <table class="signature-table">
        <tr>
            <td>
                <div class="signature-line"></div>
                <div class="signature-label">{{ __('Authorized Signature') }}</div>
            </td>
            <td class="signature-right">
                <div class="signature-line"></div>
                <div class="signature-label">{{ __('Customer Acknowledgement') }}</div>
            </td>
        </tr>
    </table>

    {{-- ==================== FOOTER ==================== --}}
    <div class="doc-footer">
        <table class="footer-table">
            <tr>
                <td class="footer-left">
                    {{ $company?->name ?? '' }}@if($companyAddress) | {{ $companyAddress }}@endif
                    @if($company?->email) | {{ $company->email }}@endif
                    @if($company?->phone) | {{ $company->phone }}@endif
                </td>
                <td class="footer-right">
                    Generated on {{ $statementDate }}
                </td>
            </tr>
        </table>
    </div>

</body>
</html>
