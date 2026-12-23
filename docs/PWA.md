# Installing Papyrus as an app

Papyrus is a server-backed web app. A browser can install it as a progressive web app (PWA), so
it opens in its own window with its own icon instead of a browser tab. The app and its data
still come from the server; installing it does not copy the library onto the device.

## What works

- Chrome and Edge on desktop offer **Install** in the address bar when the app is served over
  HTTPS or from `localhost`.
- Android Chrome offers **Install app** or **Add to Home screen**.
- iPhone and iPad use **Share**, then **Add to Home Screen**. Safari does not fire the install
  prompt event, so Settings > About shows that instruction instead of a button.
- Firefox on desktop has no native install command. Papyrus still works in a normal tab.
- Settings > About has an **Install Papyrus** row. It shows the install button when the browser
  offers one, the iOS instruction on iPhone and iPad, and the browser's own command otherwise.

The installed app keeps the same account and library. On iOS it has separate website storage
from Safari, so the reader signs in once in the installed app.

## The secure context rule

Service workers run only in a secure context. That means HTTPS, or `http://localhost` and
`http://127.0.0.1`. The packaged Windows install binds `localhost`, so it qualifies. A Docker or
other server install needs its TLS reverse proxy before the PWA can register.

A plain HTTP server on a LAN address still works as a website, but it is not installable and the
offline page cannot be registered.

## What is cached, and what is not

The service worker caches:

- the precached shell assets: `/offline.html`, `/manifest.webmanifest`, `/icon-192.png`,
  `/icon-256.png`, `/icon-512.png`, `/icon-maskable-512.png`, `/apple-touch-icon.png` and
  `/favicon.svg`;
- hashed build assets under `/build/` on demand;
- nothing else.

The other icons (`/icon-1024.png`, `/icon-maskable-192.png`, `/icon-monochrome-512.png`, the
`favicon-16.png`, `-32` and `-48` PNGs and `favicon.ico`) are not precached. The browser
fetches them over the network normally, and the fetch handler does not put them in Cache
Storage.

It deliberately does **not** cache:

- the login page, the library, search, series or reader pages;
- Livewire requests or responses;
- covers or Suwayomi page images;
- downloads;
- any authenticated HTML.

A library page in Cache Storage would outlive the session that was allowed to see it. It would
also sit in a browser profile shared by every reader on that device. The worker keeps only
public shell assets, so signing out and signing in as another reader cannot expose the first
reader's library from a cache.

The app still needs the server for the library, search and reader. When the server cannot be
reached, a navigation shows a branded offline page that says so. Chapters already downloaded by
the server are still on the server; they are not copied into the browser cache.

This is an installable app with an honest offline fallback, not an offline library. A true
offline library would need an explicit download cache, storage limits and a privacy model, and
it would duplicate the server's existing download feature.

## Updating the app

The worker's cache name includes the Papyrus version and build commit. A new release fetches the
new worker, installs the new public assets, deletes the previous `papyrus-shell-` caches and
takes control. A reader who has a page open can reload it to pick up the new assets.

To remove the installed app, use the browser's app menu and choose **Uninstall**, or open
DevTools > Application > Service Workers, unregister the worker, and clear site data. Removing
the installed app does not delete the server's library.

## Files

- `app/Http/Controllers/PwaController.php` serves the manifest and the worker.
- `resources/js/pwa.js` registers the worker and drives the About install row.
- `resources/views/pwa/service-worker.blade.php` is the worker, with the cache name tied to the
  build.
- `public/offline.html` is the self-contained fallback page.
- `resources/views/partials/head.blade.php` adds the manifest, the light and dark theme colours,
  the favicons, Apple metadata and
  version tags.
- `packaging/make-icon.php` writes every icon: the favicons, the 192, 256, 512 and 1024 icons,
  the maskable 192 and 512, the monochrome 512 and the Apple touch icon.

### Icons by platform

| Platform | Reads |
| --- | --- |
| Desktop tabs | `favicon.svg`, with `favicon.ico` and `favicon-16.png`, `-32`, `-48` for browsers without SVG favicons |
| Chrome and Edge install, desktop | manifest `any` icons, 192 to 1024 |
| Android home screen | manifest `maskable` 192 and 512, cropped to the launcher's shape |
| Android themed icons and notification badge | manifest `monochrome` 512, the book alone, read for its alpha |
| iOS and iPadOS home screen | `apple-touch-icon.png`, opaque 180, full bleed because iOS applies its own rounded mask |
| Windows shortcuts and installer | `favicon.ico`, 16, 20, 24, 32, 40, 48, 64, 128 and 256 frames |

The page's theme colour follows the backdrop rather than the brand: `#FAF9F6` in light and
`#08090B` in dark, chosen by `prefers-color-scheme`, which is what Flux's default "system"
appearance follows. The manifest carries the dark value as `theme_color` and `background_color`,
because a manifest has one colour and every layout renders dark server side. A reader who picks
light or dark by hand in Settings gets the page in that appearance, while the browser bar still
follows the system setting.

The favicon has no dark variant. The tile is opaque vermilion with a white book, and rendered at
16 and 32 pixels on `#FFFFFF` and on `#1D2027` it reads the same on both.

The manifest and worker routes are public because the browser fetches them before sign-in. The
worker response is `no-cache`; a reverse proxy or CDN must not cache `/sw.js` more aggressively
than that. The manifest may be cached for a short time.

The current Content Security Policy only sets `frame-ancestors`, so it does not block the
same-origin worker. If a fuller policy is added later, it needs `worker-src 'self'` and the
manifest and offline paths in the relevant directives.

## Verification

On 2026-12-06 a Chromium run through Playwright against a scratch checkout verified:

- the service worker registered and became active;
- Chrome reported no installability errors;
- the manifest, the 512 icon and a maskable icon were present. That run predates the completed
  icon set, so it checked only the icons that existed then and did not cover the 1024 `any`
  icon, the maskable 192 icon, the monochrome 512 icon, the favicon 16, 32 and 48 PNGs or the
  20 and 40 ICO frames;
- the About install row showed the browser fallback, then showed the button when a
  `beforeinstallprompt` event was supplied, and hid it after the prompt was answered;
- Cache Storage held only the public shell assets, with no login, library, settings, Suwayomi,
  cover or reader URLs;
- offline navigation to `/library` showed the Papyrus offline page and its retry link.

The screenshots and the run output are under `build/pwa-results/`. This is browser acceptance
evidence, not a PHP test. The completed icon set is covered by the PHP suite instead: `PwaTest`
decodes every manifest icon against its declared size, checks the corner and edge transparency
each platform expects, measures the maskable and monochrome books against the 40 percent safe
zone, checks the head favicon links and the offline light and dark theme colours, and verifies
that the ICO frames are PNGs whose 16, 32 and 48 frames are byte-identical to the favicon PNG
files. The PHP suite also covers the manifest fields, worker headers and content, head metadata,
icon sizes and the offline page's self-containment.
