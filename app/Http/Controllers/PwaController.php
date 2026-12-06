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
    private const THEME_COLOR = '#C83E2B';

    private const BACKGROUND_COLOR = '#0C0A09';

    /**
     * The install metadata a browser reads before it offers the app.
     *
     * The icons are the same files the tab and the installer use. The maskable
     * frame is separate because Android crops a maskable icon and the ordinary
     * frame has transparent corners.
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
            'background_color' => self::BACKGROUND_COLOR,
            'theme_color' => self::THEME_COLOR,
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
                    'src' => '/icon-maskable-512.png',
                    'sizes' => '512x512',
                    'type' => 'image/png',
                    'purpose' => 'maskable',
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
