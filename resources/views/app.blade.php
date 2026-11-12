<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="theme-color" content="#0f172a">
        <link rel="manifest" href="/manifest.webmanifest">
        <link rel="icon" href="/favicon.ico">
        <link rel="apple-touch-icon" href="/pwa-192.png">
        <title>{{ config('app.name', 'Laravel') }}</title>
        <meta name="description" content="SehaCore is an all-in-one business management platform — POS, inventory, accounting, HR, repairs and CRM — built for growing businesses in World Wide.">
        <meta property="og:title" content="SehaCore — All-in-One Business Management">
        <meta property="og:description" content="POS, inventory, accounting, HR, repairs and CRM in one platform — built for growing businesses in World Wide.">
        <meta property="og:type" content="website">
        <meta property="og:url" content="https://sehacore.com">
        <meta property="og:image" content="https://sehacore.com/app-logo.png">
        @viteReactRefresh
        @vite(['resources/css/app.css', 'resources/js/main.jsx'])
    </head>
    <body>
        <div id="root"></div>
    </body>
</html>
