{{-- Favicons, home-screen icons and the web app manifest shared by every HTML shell. --}}
{{-- A look with one side passes its own colour for the browser bar. --}}
@props(['themeColor' => null])
<link rel="icon" href="/favicon.svg" type="image/svg+xml">
<link rel="icon" href="/favicon.ico" sizes="32x32">
<link rel="apple-touch-icon" href="/apple-touch-icon.png">
<link rel="manifest" href="/site.webmanifest">
<meta name="theme-color" media="(prefers-color-scheme: light)" content="{{ $themeColor ?? '#fbfbfc' }}">
<meta name="theme-color" media="(prefers-color-scheme: dark)" content="{{ $themeColor ?? '#0f1011' }}">
<meta name="application-name" content="{{ config('app.name') }}">
<meta name="apple-mobile-web-app-title" content="{{ config('app.name') }}">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
