@inject('versions', 'App\Support\Versions')

<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
{{--
    The browser bar follows the page, not the brand: #FAF9F6 is the light
    backdrop and #08090B the dark one (zinc-50 and zinc-950 in app.css). The
    pair follows Flux's default "system" appearance. The manifest's theme_color
    is the dark value, because every layout renders dark server side.
--}}
<meta name="theme-color" content="#FAF9F6" media="(prefers-color-scheme: light)" />
<meta name="theme-color" content="#08090B" media="(prefers-color-scheme: dark)" />
<meta name="apple-mobile-web-app-capable" content="yes" />
<meta name="mobile-web-app-capable" content="yes" />
<meta name="apple-mobile-web-app-status-bar-style" content="default" />
<meta name="apple-mobile-web-app-title" content="Papyrus" />
<meta name="app-version" content="{{ $versions->papyrus() ?? 'dev' }}" />
<meta name="app-build" content="{{ $versions->commit() ?? 'dev' }}" />

{{--
    Needed by the reader, which posts progress with fetch during reading and with
    sendBeacon on page close. Neither is a Livewire request, so neither picks up a
    token automatically. It reads this meta tag rather than a cookie, because
    sendBeacon cannot set headers.
--}}
<meta name="csrf-token" content="{{ csrf_token() }}" />

<title>
    {{ filled($title ?? null) ? $title.' - '.config('app.name', 'Laravel') : config('app.name', 'Laravel') }}
</title>

<link rel="icon" href="/favicon.svg" type="image/svg+xml">
<link rel="icon" href="/favicon.ico" sizes="any">
<link rel="icon" href="/favicon-16.png" type="image/png" sizes="16x16">
<link rel="icon" href="/favicon-32.png" type="image/png" sizes="32x32">
<link rel="icon" href="/favicon-48.png" type="image/png" sizes="48x48">
<link rel="apple-touch-icon" href="/apple-touch-icon.png">
<link rel="manifest" href="/manifest.webmanifest">

@fonts

@vite('resources/css/app.css')
@vite('resources/js/pwa.js')
@fluxAppearance
