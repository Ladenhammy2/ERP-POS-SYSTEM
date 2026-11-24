<!DOCTYPE html>
<html>
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
    <title>{{ __('Repair Intake') }} — {{ $job->job_sheet_no }}</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'DejaVu Sans', Arial, sans-serif; font-size: 11px; color: #374151; padding: 16mm; }
        .header { text-align: center; margin-bottom: 14px; }
        .company { font-size: 16px; font-weight: bold; color: #111827; }
        .doc-title { font-size: 12px; letter-spacing: 2px; text-transform: uppercase; color: #6b7280; margin-top: 4px; }
        .job-no { font-size: 14px; font-weight: bold; margin-top: 6px; }
        table { width: 100%; border-collapse: collapse; }
        .section { margin-top: 12px; }
        .section-title { font-size: 10px; font-weight: bold; text-transform: uppercase; letter-spacing: 1px; color: #6b7280; border-bottom: 1px solid #e5e7eb; padding-bottom: 3px; margin-bottom: 6px; }
        .kv td { padding: 2px 0; vertical-align: top; }
        .kv td.k { width: 38%; color: #6b7280; }
        .kv td.v { font-weight: 600; color: #111827; }
        .checklist td { padding: 2px 0; }
        .status-pill { display: inline-block; padding: 2px 10px; border-radius: 10px; font-weight: bold; background: #eef2ff; color: #3730a3; }
        .terms { font-size: 9px; color: #6b7280; white-space: pre-wrap; }
        .barcode { text-align: center; margin-top: 14px; }
        .footer { text-align: center; margin-top: 16px; font-size: 9px; color: #9ca3af; }
        .sig { margin-top: 30px; }
        .sig td { width: 50%; padding-top: 24px; border-top: none; }
        .sig .line { border-top: 1px solid #9ca3af; padding-top: 4px; text-align: center; color: #6b7280; font-size: 9px; }
    </style>
</head>
<body>
    <div class="header">
        <div class="company">{{ $company->name ?? 'Company' }}</div>
        @if($company?->address)<div>{{ $company->address }}</div>@endif
        @if($company?->phone)<div>{{ $company->phone }}</div>@endif
        <div class="doc-title">{{ __('Repair Intake Receipt') }}</div>
        <div class="job-no">{{ $job->job_sheet_no }}</div>
        <div>{{ __('Received') }}: {{ $job->created_at?->format('Y-m-d H:i') }}</div>
    </div>

    @if($barcodeSvg)
        <div class="barcode">{!! $barcodeSvg !!}</div>
    @endif

    <div class="section">
        <div class="section-title">{{ __('Customer') }}</div>
        <table class="kv">
            <tr><td class="k">{{ __('Name') }}</td><td class="v">{{ $job->customer?->name }}</td></tr>
            @if($job->customer?->phone)<tr><td class="k">{{ __('Phone') }}</td><td class="v">{{ $job->customer->phone }}</td></tr>@endif
            @if($job->customer?->email)<tr><td class="k">{{ __('Email') }}</td><td class="v">{{ $job->customer->email }}</td></tr>@endif
        </table>
    </div>

    <div class="section">
        <div class="section-title">{{ __('Device') }}</div>
        <table class="kv">
            <tr><td class="k">{{ __('Brand / Model') }}</td><td class="v">{{ trim(($job->brand?->name ?? '').' '.($job->deviceModel?->name ?? '')) ?: '—' }}</td></tr>
            @if($job->serial_imei)<tr><td class="k">{{ __('Serial / IMEI') }}</td><td class="v">{{ $job->serial_imei }}</td></tr>@endif
            @if($job->has_password)<tr><td class="k">{{ __('Password / Pattern') }}</td><td class="v">{{ __('Provided (secured)') }}</td></tr>@endif
            @if($job->condition_notes)<tr><td class="k">{{ __('Condition') }}</td><td class="v">{{ $job->condition_notes }}</td></tr>@endif
        </table>
    </div>

    @if($job->checklist_results)
        <div class="section">
            <div class="section-title">{{ __('Intake Checklist') }}</div>
            <table class="checklist">
                @foreach($job->checklist_results as $item)
                    <tr>
                        <td style="width:14px;">{{ !empty($item['checked']) ? '☑' : '☐' }}</td>
                        <td>{{ $item['label'] ?? '' }}@if(!empty($item['note'])) — <em>{{ $item['note'] }}</em>@endif</td>
                    </tr>
                @endforeach
            </table>
        </div>
    @endif

    @if($job->issue_description)
        <div class="section">
            <div class="section-title">{{ __('Reported Issue') }}</div>
            <div>{{ $job->issue_description }}</div>
        </div>
    @endif

    <div class="section">
        <div class="section-title">{{ __('Service') }}</div>
        <table class="kv">
            <tr><td class="k">{{ __('Status') }}</td><td class="v"><span class="status-pill">{{ $job->status?->name }}</span></td></tr>
            @if($job->technician)<tr><td class="k">{{ __('Technician') }}</td><td class="v">{{ $job->technician->name }}</td></tr>@endif
            @if($job->expected_delivery_at)<tr><td class="k">{{ __('Expected delivery') }}</td><td class="v">{{ $job->expected_delivery_at->format('Y-m-d') }}</td></tr>@endif
            @if($job->estimated_charge !== null)<tr><td class="k">{{ __('Estimated charge') }}</td><td class="v">{{ number_format((float) $job->estimated_charge, 2) }}</td></tr>@endif
        </table>
    </div>

    @if($settings->terms_and_conditions)
        <div class="section">
            <div class="section-title">{{ __('Terms & Conditions') }}</div>
            <div class="terms">{{ $settings->terms_and_conditions }}</div>
        </div>
    @endif

    <table class="sig">
        <tr>
            <td style="padding-right:20px;"><div class="line">{{ __('Customer Signature') }}</div></td>
            <td style="padding-left:20px;"><div class="line">{{ __('Received By') }}</div></td>
        </tr>
    </table>

    <div class="footer">{{ __('Keep this receipt — present it (or the code above) to collect your device.') }}</div>
</body>
</html>
