<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <x-app-icons />
    @if (app()->runningUnitTests())
        <meta name="yak-embed-log" content="1">
    @endif
    @if (config('sentry.frontend_dsn'))
        <meta name="yak-sentry-dsn" content="{{ config('sentry.frontend_dsn') }}">
        <meta name="yak-sentry-environment" content="{{ app()->environment() }}">
        <meta name="yak-sentry-release" content="{{ config('sentry.release') }}">
    @endif
    @if (config('broadcasting.default') === 'reverb' && config('broadcasting.connections.reverb.key'))
        <meta name="yak-reverb-key" content="{{ config('broadcasting.connections.reverb.key') }}">
    @endif
    @viteReactRefresh
    @vite(['resources/css/app.css', 'resources/js/app.tsx'])
    <x-inertia::head>
        <title>{{ config('app.name') }}</title>
    </x-inertia::head>
</head>
<body>
    <x-inertia::app />
</body>
</html>
