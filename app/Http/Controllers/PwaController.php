<?php

namespace App\Http\Controllers;

use App\Support\Versions;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The web app manifest and the service worker.
 *
 * ## Why the worker is served from Laravel
 *
 * The cache name has to follow the install version and build. A static file would
 * either carry a hand-maintained number or never change, and a worker that does
 * not change is a worker that keeps serving the previous release's offline page.
 * The response also has to say `no-cache`, which is easier to guarantee here than
 * in every reverse proxy configuration.
 *
 * ## Why the worker caches so little
 *
 * Papyrus is server-rendered. Caching an authenticated page would put one
 * reader's library in a browser cache shared by everybody who uses that profile,
 * and a cached page would outlive the session that was allowed to see it. The
 * worker caches public icons, the manifest and an offline page, and it caches
 * hashed build assets on demand. Everything else, including Livewire updates,
 * covers, reader pages and downloads, stays on the network.
 */
final class PwaController extends Controller
{
    /**
     * The dark backdrop, `--color-zinc-950` under `.dark` in resources/css/app.css,
     * oklch(0.138 0.005 260) converted to sRGB.
     *
     * A manifest holds one colour for the splash and the window before the page
     * loads. Every layout renders `class="dark"` server side, so the default is
     * the dark backdrop, and the page's own theme-color pair in the head partial
     * takes over once it loads. The brand vermilion here used to flash before that
     * pair replaced it.
     */
    private const INK = '#08090B';

    /**
     * The install metadata a browser reads before it offers the app.
     *
     * The icons are the same files the tab and the installer use. The maskable
     * frames are separate because Android crops a maskable icon and the ordinary
     * frame has transparent corners. The monochrome frame is the book alone,
     * because Android reads only its alpha for the notification badge and for
     * launchers that tint every icon to the wallpaper.
     */
    public function manifest(): JsonResponse
    {
        return response()->json([
            'id' => '/',
            'name' => 'Papyrus',
            'short_name' => 'Papyrus',
            'description' => 'A self-hosted manga reader for Suwayomi.',
            'lang' => 'en',
            'dir' => 'ltr',
            'start_url' => '/',
            'scope' => '/',
            'display' => 'standalone',
            'orientation' => 'any',
            'background_color' => self::INK,
            'theme_color' => self::INK,
            'categories' => ['books', 'entertainment'],
            'prefer_related_applications' => false,
            'icons' => [
                [
                    'src' => '/icon-192.png',
                    'sizes' => '192x192',
                    'type' => 'image/png',
                    'purpose' => 'any',
                ],
                [
                    'src' => '/icon-256.png',
                    'sizes' => '256x256',
                    'type' => 'image/png',
                    'purpose' => 'any',
                ],
                [
                    'src' => '/icon-512.png',
                    'sizes' => '512x512',
                    'type' => 'image/png',
                    'purpose' => 'any',
                ],
                [
                    'src' => '/icon-1024.png',
                    'sizes' => '1024x1024',
                    'type' => 'image/png',
                    'purpose' => 'any',
                ],
                [
                    'src' => '/icon-maskable-192.png',
                    'sizes' => '192x192',
                    'type' => 'image/png',
                    'purpose' => 'maskable',
                ],
                [
                    'src' => '/icon-maskable-512.png',
                    'sizes' => '512x512',
                    'type' => 'image/png',
                    'purpose' => 'maskable',
                ],
                [
                    'src' => '/icon-monochrome-512.png',
                    'sizes' => '512x512',
                    'type' => 'image/png',
                    'purpose' => 'monochrome',
                ],
            ],
        ], 200, ['Content-Type' => 'application/manifest+json']);
    }

    /**
     * The worker script, with the cache name tied to this build.
     */
    public function serviceWorker(Versions $versions): Response
    {
        return response()
            ->view('pwa.service-worker', [
                'version' => $versions->papyrus() ?? 'dev',
                'build' => $versions->commit() ?? 'dev',
            ])
            ->header('Content-Type', 'application/javascript; charset=utf-8')
            ->header('Cache-Control', 'no-cache, no-store, must-revalidate')
            ->header('Service-Worker-Allowed', '/');
    }
}
