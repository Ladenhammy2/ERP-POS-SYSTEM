<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ __('Client Portal') }}</title>
    @if (file_exists(public_path('hot')))
        @php $hotFile = file_get_contents(public_path('hot')); @endphp
        <script type="module">
            import RefreshRuntime from "{{ rtrim($hotFile) }}/@react-refresh"
            RefreshRuntime.injectIntoGlobalHook(window)
            window.$RefreshReg$ = () => {}
            window.$RefreshSig$ = () => (type) => type
            window.__vite_plugin_react_preamble_installed__ = true
        </script>
    @endif
    <script>window.__CRM_LOCALE__ = @json(app()->getLocale());</script>
    @vite(['resources/css/app.css', 'Modules/Crm/Resources/assets/js/portal.jsx'])
</head>
<body class="bg-gray-100 antialiased">
    <div id="crm-portal-root"></div>
</body>
</html>
