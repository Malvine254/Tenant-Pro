<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#071226">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="Starmax">
    <link rel="manifest" href="{{ asset('manifest.webmanifest') }}">
    <link rel="icon" type="image/png" href="{{ asset('pwa/icon-192.png') }}">
    <link rel="apple-touch-icon" href="{{ asset('pwa/icon-192.png') }}">
    <title>Starmax Tenant Services</title>
    <link rel="stylesheet" href="{{ asset('pwa/app.css') }}?v=10">
</head>
<body>
    <div id="app"><div class="splash"><img src="{{ asset('pwa/icon-192.png') }}" alt="Starmax"><p>Loading…</p><a href="{{ route('downloads.apk.public') }}">Download Android app (APK)</a></div></div>
    <div id="toast" class="toast" hidden></div>
    <script>window.PWA = { api: @json(url('/api/web')), base: @json(url('/app')), apkUrl: @json(url('/download/apk')) };</script>
    <script src="{{ asset('pwa/app.js') }}?v=11"></script>
</body>
</html>
