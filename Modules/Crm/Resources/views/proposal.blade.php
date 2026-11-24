<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $proposal->subject }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 12px; color: #1f2937; }
        .header { border-bottom: 2px solid #111827; padding-bottom: 12px; margin-bottom: 20px; }
        .header h1 { margin: 0; font-size: 20px; }
        .meta { color: #6b7280; font-size: 11px; }
        .body { line-height: 1.6; }
        .footer { margin-top: 40px; padding-top: 10px; border-top: 1px solid #d1d5db; font-size: 10px; color: #9ca3af; }
        table { border-collapse: collapse; width: 100%; }
    </style>
</head>
<body>
    <div class="header">
        <h1>{{ $proposal->subject }}</h1>
        <div class="meta">
            @if($company) {{ $company->name }} &middot; @endif
            {{ __('Prepared for') }} {{ $contact->display_name }}
            @if($contact->company_name) ({{ $contact->company_name }}) @endif
            &middot; {{ now()->toFormattedDateString() }}
        </div>
    </div>

    <div class="body">{!! $proposal->body !!}</div>

    <div class="footer">
        {{ __('Proposal') }} #{{ $proposal->id }} &middot; {{ __('Status') }}: {{ __(ucfirst($proposal->status)) }}
        @if($proposal->sent_at) &middot; {{ __('Sent') }} {{ $proposal->sent_at->toFormattedDateString() }} @endif
    </div>
</body>
</html>
