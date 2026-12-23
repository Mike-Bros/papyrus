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
        $this->assertSame('/', $manifest['id']);
        $this->assertSame('#08090B', $manifest['theme_color']);
        $this->assertSame('#08090B', $manifest['background_color']);
        $this->assertFalse($manifest['prefer_related_applications']);

        $icons = collect($manifest['icons']);

        foreach (['any' => ['192x192', '512x512'], 'maskable' => ['192x192', '512x512'], 'monochrome' => ['512x512']] as $purpose => $sizes) {
            foreach ($sizes as $size) {
                $this->assertTrue(
                    $icons->contains(fn (array $icon): bool => $icon['purpose'] === $purpose && $icon['sizes'] === $size),
                    "no {$purpose} icon at {$size}",
                );
            }
        }

        // A declared size that does not match the file makes Chrome skip the icon, or scale the
        // wrong one, so every entry is decoded rather than only checked for existence.
        foreach ($icons as $icon) {
            $path = public_path(ltrim((string) $icon['src'], '/'));

            $this->assertFileExists($path);
            $this->assertSame('image/png', $icon['type']);

            $image = getimagesize($path);

            $this->assertNotFalse($image, $icon['src'].' is not a readable image');
            $this->assertSame(IMAGETYPE_PNG, $image[2], $icon['src'].' type');
            $this->assertSame($icon['sizes'], $image[0].'x'.$image[1], $icon['src'].' declared size');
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
        $response->assertSee('<meta name="theme-color" content="#FAF9F6" media="(prefers-color-scheme: light)" />', false);
        $response->assertSee('<meta name="theme-color" content="#08090B" media="(prefers-color-scheme: dark)" />', false);
        $response->assertSee('href="/favicon.svg"', false);
        $response->assertSee('href="/favicon.ico"', false);
        $response->assertSee('href="/favicon-32.png"', false);
        $response->assertSee('rel="apple-touch-icon"', false);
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
            'favicon-16.png' => 16,
            'favicon-32.png' => 32,
            'favicon-48.png' => 48,
            'icon-192.png' => 192,
            'icon-256.png' => 256,
            'icon-512.png' => 512,
            'icon-1024.png' => 1024,
            'icon-maskable-192.png' => 192,
            'icon-maskable-512.png' => 512,
            'icon-monochrome-512.png' => 512,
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

    /**
     * iOS composites a transparent touch icon onto black and a launcher crops a maskable icon to its
     * own shape, so those must be opaque to the corner. A monochrome icon is read for its alpha
     * alone, so its corner must be clear or the badge is a filled square.
     */
    public function test_platform_icons_have_the_corners_their_platform_expects(): void
    {
        $expected = [
            'apple-touch-icon.png' => 0,
            'icon-maskable-192.png' => 0,
            'icon-maskable-512.png' => 0,
            'icon-monochrome-512.png' => 127,
            'icon-512.png' => 127,
        ];

        foreach ($expected as $file => $alpha) {
            $image = imagecreatefrompng(public_path($file));

            $this->assertInstanceOf(\GdImage::class, $image, $file);

            // GD's alpha is 7 bit with 127 as fully transparent.
            $this->assertSame($alpha, ((int) imagecolorat($image, 0, 0) >> 24) & 0x7F, $file.' corner alpha');
        }
    }

    /**
     * The installer, the shortcuts and the uninstaller all read this one file, so its frames are
     * pinned: 20 and 40 are the 125 percent steps of Windows' 16 and 32 pixel shell icons.
     */
    public function test_the_windows_icon_carries_every_shell_frame(): void
    {
        $bytes = (string) file_get_contents(public_path('favicon.ico'));
        $header = unpack('vreserved/vtype/vcount', substr($bytes, 0, 6));

        $this->assertIsArray($header);
        $this->assertSame(1, $header['type']);

        $sizes = [];

        for ($index = 0; $index < $header['count']; $index++) {
            $entry = unpack('Cwidth/Cheight/Ccolours/Creserved/vplanes/vbits/Vlength/Voffset', substr($bytes, 6 + ($index * 16), 16));

            $this->assertIsArray($entry);

            $px = $entry['width'] === 0 ? 256 : $entry['width'];
            $frame = getimagesizefromstring(substr($bytes, $entry['offset'], $entry['length']));

            $this->assertNotFalse($frame, "frame {$index} is not readable");
            $this->assertSame([$px, $px], [$frame[0], $frame[1]], "frame {$index} size");

            $sizes[] = $px;
        }

        $this->assertSame([16, 20, 24, 32, 40, 48, 64, 128, 256], $sizes);
    }
}
