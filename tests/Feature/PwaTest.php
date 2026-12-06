<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The install metadata and the worker's public surface.
 *
 * The worker itself is exercised in a browser, because a PHP request cannot run
 * a fetch handler. These tests pin the contract the browser depends on: the
 * manifest fields and icons, the worker headers, and the fact that the offline
 * page is self-contained.
 */
class PwaTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_manifest_is_installable_metadata(): void
    {
        $response = $this->get('/manifest.webmanifest');

        $response->assertOk();
        $this->assertSame('application/manifest+json', $response->headers->get('Content-Type'));

        $manifest = $response->json();

        $this->assertIsArray($manifest);
        $this->assertSame('Papyrus', $manifest['name']);
        $this->assertSame('Papyrus', $manifest['short_name']);
        $this->assertSame('/', $manifest['start_url']);
        $this->assertSame('/', $manifest['scope']);
        $this->assertSame('standalone', $manifest['display']);
        $this->assertSame('#C83E2B', $manifest['theme_color']);
        $this->assertFalse($manifest['prefer_related_applications']);

        $icons = collect($manifest['icons']);

        $this->assertContains('192x192', $icons->pluck('sizes')->all());
        $this->assertContains('512x512', $icons->pluck('sizes')->all());
        $this->assertContains('maskable', $icons->pluck('purpose')->all());

        foreach ($icons as $icon) {
            $this->assertFileExists(public_path(ltrim((string) $icon['src'], '/')));
        }
    }

    public function test_the_service_worker_is_public_and_uncached(): void
    {
        $response = $this->get('/sw.js');

        $response->assertOk();
        $this->assertStringContainsString(
            'application/javascript',
            (string) $response->headers->get('Content-Type'),
        );
        $this->assertStringContainsString('no-cache', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('/', $response->headers->get('Service-Worker-Allowed'));

        $body = (string) $response->getContent();

        $this->assertStringContainsString('papyrus-shell-', $body);
        $this->assertStringContainsString('/offline.html', $body);
        $this->assertStringContainsString('/build/', $body);
        $this->assertStringContainsString("request.mode === 'navigate'", $body);
        $this->assertStringNotContainsString('/livewire', $body);
        $this->assertStringNotContainsString('/suwayomi', $body);
        $this->assertStringNotContainsString('/covers', $body);
    }

    public function test_every_page_links_the_manifest_and_install_metadata(): void
    {
        $response = $this->get('/login');

        $response->assertOk();
        $response->assertSee('rel="manifest"', false);
        $response->assertSee('/manifest.webmanifest', false);
        $response->assertSee('name="theme-color"', false);
        $response->assertSee('name="apple-mobile-web-app-capable"', false);
        $response->assertSee('name="mobile-web-app-capable"', false);
        $response->assertSee('name="app-version"', false);
        $response->assertSee('name="app-build"', false);
    }

    public function test_the_offline_page_is_self_contained(): void
    {
        $path = public_path('offline.html');

        $this->assertFileExists($path);

        $html = (string) file_get_contents($path);

        $this->assertStringContainsString('Papyrus is offline', $html);
        $this->assertStringContainsString('href="/"', $html);
        $this->assertStringNotContainsString('http://', $html);
        $this->assertStringNotContainsString('https://', $html);
    }

    public function test_the_manifest_and_touch_icons_are_pngs_of_the_right_size(): void
    {
        $expected = [
            'icon-192.png' => 192,
            'icon-256.png' => 256,
            'icon-512.png' => 512,
            'icon-maskable-512.png' => 512,
            'apple-touch-icon.png' => 180,
        ];

        foreach ($expected as $file => $size) {
            $image = getimagesize(public_path($file));

            $this->assertNotFalse($image, $file.' is not a readable image');
            $this->assertSame($size, $image[0], $file.' width');
            $this->assertSame($size, $image[1], $file.' height');
            $this->assertSame(IMAGETYPE_PNG, $image[2], $file.' type');
        }
    }
}
