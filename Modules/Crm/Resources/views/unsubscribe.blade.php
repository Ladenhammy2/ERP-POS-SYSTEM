<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('Unsubscribe') }}</title>
    <style>
        body { font-family: system-ui, sans-serif; background: #f3f4f6; display: flex; align-items: center; justify-content: center; min-height: 100vh; margin: 0; }
        .card { background: #fff; border-radius: 12px; box-shadow: 0 1px 3px rgba(0,0,0,.1); padding: 2rem; max-width: 26rem; text-align: center; }
        h1 { font-size: 1.15rem; color: #111827; margin: 0 0 .75rem; }
        p { color: #6b7280; font-size: .9rem; }
        button { background: #4f46e5; color: #fff; border: 0; border-radius: 8px; padding: .6rem 1.4rem; font-size: .9rem; cursor: pointer; }
        button:hover { background: #4338ca; }
        .ok { color: #059669; font-weight: 600; }
    </style>
</head>
<body>
    <div class="card">
        @if (!empty($done))
            <h1 class="ok">{{ __('Unsubscribed') }}</h1>
            <p>{{ __('You have been removed from our marketing messages. You may still receive transactional updates about your account.') }}</p>
        @elseif ($already)
            <h1>{{ __('Already unsubscribed') }}</h1>
            <p>{{ __('This address was already removed from our marketing messages.') }}</p>
        @elseif ($found)
            <h1>{{ __('Unsubscribe from marketing messages?') }}</h1>
            <p>{{ __('Click below to stop receiving marketing emails and SMS messages from us.') }}</p>
            <form method="POST" action="{{ url('/crm/unsubscribe/'.$token) }}">
                @csrf
                <button type="submit">{{ __('Unsubscribe') }}</button>
            </form>
        @else
            <h1>{{ __('Link not valid') }}</h1>
            <p>{{ __('This unsubscribe link is invalid or has expired.') }}</p>
        @endif
    </div>
</body>
</html>
