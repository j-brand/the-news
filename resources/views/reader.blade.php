<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => ($appearance ?? 'system') == 'dark'])>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="theme-color" content="#FAF8F2" media="(prefers-color-scheme: light)">
        <meta name="theme-color" content="#12110D" media="(prefers-color-scheme: dark)">

        {{-- Apply dark mode before first paint (same logic as app.blade.php) --}}
        <script nonce="{{ Vite::cspNonce() }}">
            (function() {
                const appearance = '{{ $appearance ?? "system" }}';

                if (appearance === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches) {
                    document.documentElement.classList.add('dark');
                }
            })();
        </script>

        <style>
            html {
                background-color: #FAF8F2;
            }

            html.dark {
                background-color: #12110D;
            }
        </style>

        <title>{{ config('app.name', 'Laravel') }}</title>

        <link rel="icon" href="/icons/icon.svg" type="image/svg+xml">
        <link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">
        <link rel="manifest" href="/manifest.webmanifest">
        <meta name="mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">

        @fonts

        @vite(['resources/css/app.css', 'resources/js/reader/main.ts'])
    </head>
    <body class="font-sans antialiased">
        <div id="reader"></div>
    </body>
</html>
