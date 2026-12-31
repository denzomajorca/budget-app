<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, viewport-fit=cover">

        <link rel="icon" href="/favicon.svg" type="image/svg+xml">

        {{-- Opens like an app from the iPhone Home Screen --}}
        <link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">
        <link rel="manifest" href="/manifest.json">
        <meta name="mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-title" content="{{ config('app.name', 'Budget') }}">
        <meta name="apple-mobile-web-app-status-bar-style" content="black">

        {{-- Pick dark or light before the first paint; same rule as useAppearance.ts --}}
        <script>
            (function () {
                var saved = null;
                try { saved = localStorage.getItem('appearance'); } catch (e) {}
                var look = saved || (matchMedia('(max-width: 767px)').matches ? 'dark' : 'system');
                var dark = look === 'dark' || (look === 'system' && matchMedia('(prefers-color-scheme: dark)').matches);
                document.documentElement.classList.toggle('dark', dark);

                // Phone text size from More; same rule as lib/textSize.ts
                try {
                    var size = Number(localStorage.getItem('phone-text'));
                    if (size >= 0.75 && size <= 1.2) document.documentElement.style.setProperty('--phone-text', size);
                } catch (e) {}
            })();
        </script>
        <title inertia>{{ config('app.name', 'Budget') }}</title>

        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600" rel="stylesheet" />

        @routes
        @vite(['resources/js/app.ts'])
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
    </body>
</html>
