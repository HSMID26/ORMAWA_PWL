<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ config('app.name', 'Laravel') }}</title>

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600&display=swap" rel="stylesheet" />

        <!-- Scripts -->
        @vite(['resources/css/app.css', 'resources/js/app.js'])

        @php
            $rawGaId = $organization->ga_tracking_id ?? ($setting->ga_tracking_id ?? Auth::user()?->organization?->ga_tracking_id ?? null);
            $gaTrackingId = (!empty($rawGaId) && \App\Services\SecurityService::isValidGaTrackingId($rawGaId)) ? trim($rawGaId) : null;
        @endphp

        @if(!empty($gaTrackingId))
            <!-- Google tag (gtag.js) - Google Analytics 4 -->
            <script async src="https://www.googletagmanager.com/gtag/js?id={{ urlencode($gaTrackingId) }}"></script>
            <script>
                window.dataLayer = window.dataLayer || [];
                function gtag(){dataLayer.push(arguments);}
                gtag('js', new Date());
                gtag('config', @json($gaTrackingId));
            </script>
        @endif
    </head>
    <body class="font-sans antialiased">
        <div class="min-h-screen bg-gray-100 dark:bg-gray-900">
            @include('layouts.navigation')

            <!-- Page Heading -->
            @isset($header)
                <header class="bg-white dark:bg-gray-800 shadow">
                    <div class="max-w-7xl mx-auto py-6 px-4 sm:px-6 lg:px-8">
                        {{ $header }}
                    </div>
                </header>
            @endisset

            <!-- Page Content -->
            <main>
                {{ $slot }}
            </main>
        </div>

        <!-- Global Search & Command Palette Modal (Ctrl+K) -->
        <x-global-search-modal />
    </body>
</html>
