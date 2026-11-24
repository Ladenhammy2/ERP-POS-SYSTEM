<!DOCTYPE html>
<html>
<head><meta charset="utf-8"></head>
<body style="font-family:Arial,Helvetica,sans-serif;background:#f4f6f8;padding:24px;color:#0f172a;">
    <div style="max-width:520px;margin:0 auto;background:#ffffff;border-radius:12px;padding:32px;border:1px solid #e2e8f0;">
        <h2 style="margin:0 0 12px;color:#0795ad;">{{ __('Password Reset') }}</h2>
        <p style="margin:0 0 16px;font-size:14px;line-height:1.6;">
            Hi {{ $recipientName }},
        </p>
        <p style="margin:0 0 16px;font-size:14px;line-height:1.6;">
            We received a request to reset the password for your {{ config('mail.from.name') ?: config('app.name') }} account.
            Click the button below to choose a new password. This link expires in
            <strong>{{ $expireMinutes }} minutes</strong>.
        </p>
        <p style="margin:24px 0;text-align:center;">
            <a href="{{ $resetUrl }}" style="display:inline-block;background:#0795ad;color:#ffffff;text-decoration:none;font-weight:600;padding:12px 28px;border-radius:9999px;font-size:14px;">
                Reset Password
            </a>
        </p>
        <p style="margin:0 0 16px;font-size:13px;line-height:1.6;color:#475569;">
            If the button doesn't work, paste this URL into your browser:<br>
            <span style="word-break:break-all;color:#0795ad;">{{ $resetUrl }}</span>
        </p>
        <p style="margin:0;font-size:13px;line-height:1.6;color:#475569;">
            If you didn't request this, ignore this email — your password stays unchanged.
        </p>
    </div>
</body>
</html>
