<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ __('Account Suspended') }} — {{ config('app.name') }}</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
            background: #f1f5f9;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 1.5rem;
        }
        .card {
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 1rem;
            box-shadow: 0 10px 25px rgba(15, 23, 42, .08);
            max-width: 28rem;
            width: 100%;
            padding: 2.5rem 2rem;
            text-align: center;
        }
        .icon {
            width: 4rem; height: 4rem;
            margin: 0 auto 1.25rem;
            border-radius: 9999px;
            background: #fee2e2;
            display: flex; align-items: center; justify-content: center;
        }
        .icon svg { width: 2rem; height: 2rem; color: #dc2626; }
        h1 { font-size: 1.375rem; font-weight: 700; color: #1e293b; }
        .company { margin-top: .25rem; font-size: .9rem; color: #64748b; }
        .message { margin-top: 1rem; font-size: .925rem; line-height: 1.6; color: #475569; }
        .contacts { margin-top: 1.5rem; display: flex; flex-direction: column; gap: .625rem; }
        .contact {
            display: flex; align-items: center; justify-content: center; gap: .5rem;
            padding: .7rem 1rem;
            border: 1px solid #e2e8f0; border-radius: .625rem;
            font-size: .9rem; color: #334155; text-decoration: none;
            transition: border-color .15s, background .15s;
        }
        .contact:hover { border-color: #818cf8; background: #eef2ff; }
        .contact svg { width: 1rem; height: 1rem; color: #4f46e5; }
        .logout {
            margin-top: 1.75rem;
            display: inline-block;
            padding: .55rem 1.4rem;
            border: none; border-radius: .625rem;
            background: #e2e8f0; color: #334155;
            font-size: .85rem; font-weight: 500; cursor: pointer;
        }
        .logout:hover { background: #cbd5e1; }
    </style>
</head>
<body>
    <div class="card">
        <div class="icon">
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" d="M18.364 18.364A9 9 0 005.636 5.636m12.728 12.728A9 9 0 015.636 5.636m12.728 12.728L5.636 5.636" />
            </svg>
        </div>
        <h1>{{ __('Account Suspended') }}</h1>
        @if (!empty($companyName))
            <p class="company">{{ $companyName }}</p>
        @endif
        <p class="message">
            {{ __('This business account has been suspended and access is temporarily disabled. If you believe this is a mistake, please contact our support team.') }}
        </p>

        <div class="contacts">
            @if (!empty($supportEmail))
                <a class="contact" href="mailto:{{ $supportEmail }}">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M21.75 6.75v10.5a2.25 2.25 0 01-2.25 2.25h-15a2.25 2.25 0 01-2.25-2.25V6.75m19.5 0A2.25 2.25 0 0019.5 4.5h-15a2.25 2.25 0 00-2.25 2.25m19.5 0v.243a2.25 2.25 0 01-1.07 1.916l-7.5 4.615a2.25 2.25 0 01-2.36 0L3.32 8.91a2.25 2.25 0 01-1.07-1.916V6.75" />
                    </svg>
                    {{ $supportEmail }}
                </a>
            @endif
            @if (!empty($supportPhone))
                <a class="contact" href="tel:{{ $supportPhone }}">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 6.75c0 8.284 6.716 15 15 15h2.25a2.25 2.25 0 002.25-2.25v-1.372c0-.516-.351-.966-.852-1.091l-4.423-1.106c-.44-.11-.902.055-1.173.417l-.97 1.293c-.282.376-.769.542-1.21.38a12.035 12.035 0 01-7.143-7.143c-.162-.441.004-.928.38-1.21l1.293-.97c.363-.271.527-.734.417-1.173L6.963 3.102a1.125 1.125 0 00-1.091-.852H4.5A2.25 2.25 0 002.25 4.5v2.25z" />
                    </svg>
                    {{ $supportPhone }}
                </a>
            @endif
            @if (empty($supportEmail) && empty($supportPhone))
                <p class="message">{{ __('Contact your service provider for assistance.') }}</p>
            @endif
        </div>

        <button class="logout" onclick="logout()">{{ __('Log out') }}</button>
    </div>

    <script>
        async function logout() {
            try {
                await fetch('{{ url('api/logout') }}', {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'application/json',
                    },
                    credentials: 'same-origin',
                });
            } finally {
                window.location.href = '{{ url('/') }}';
            }
        }
    </script>
</body>
</html>
