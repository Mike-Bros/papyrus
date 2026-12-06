@inject('versions', 'App\Support\Versions')

<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<meta name="theme-color" content="#C83E2B" />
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
<link rel="apple-touch-icon" href="/apple-touch-icon.png">
<link rel="manifest" href="/manifest.webmanifest">

@fonts

@vite('resources/css/app.css')
@vite('resources/js/pwa.js')
@fluxAppearance
