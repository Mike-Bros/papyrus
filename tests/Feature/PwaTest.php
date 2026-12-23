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
        $response->assertSee('href="/favicon-16.png"', false);
        $response->assertSee('href="/favicon-32.png"', false);
        $response->assertSee('href="/favicon-48.png"', false);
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

        // The browser bar pair is pinned in the head partial: #FAF9F6 is the light
        // backdrop (zinc-50 in app.css) and #08090B the dark one (zinc-950). The offline
        // page must carry the same pair, in its metas and in its own palette, or the
        // browser bar and the page background disagree in dark mode.
        $this->assertStringContainsString('<meta name="theme-color" content="#FAF9F6" media="(prefers-color-scheme: light)">', $html);
        $this->assertStringContainsString('<meta name="theme-color" content="#08090B" media="(prefers-color-scheme: dark)">', $html);
        $this->assertStringContainsString('--bg: #08090B;', $html);
        $this->assertStringContainsString('--bg: #FAF9F6;', $html);
        $this->assertStringContainsString('--card: #111315;', $html);
        $this->assertStringContainsString('--ink: #EBEDEF;', $html);
        $this->assertStringContainsString('--muted: #A3A5AA;', $html);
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

            $width = imagesx($image);
            $height = imagesy($image);
            $corners = [
                [0, 0],
                [$width - 1, 0],
                [0, $height - 1],
                [$width - 1, $height - 1],
            ];

            // GD's alpha is 7 bit with 127 as fully transparent. Every corner is
            // checked, not only the top left, because a launcher mask or iOS
            // compositing exposes whichever corner happens to be clear.
            foreach ($corners as [$x, $y]) {
                $this->assertSame($alpha, ((int) imagecolorat($image, $x, $y) >> 24) & 0x7F, $file." corner alpha at {$x},{$y}");
            }

            if ($file === 'icon-monochrome-512.png') {
                $edges = [
                    [intdiv($width, 2), 0],
                    [intdiv($width, 2), $height - 1],
                    [0, intdiv($height, 2)],
                    [$width - 1, intdiv($height, 2)],
                ];

                foreach ($edges as [$x, $y]) {
                    $this->assertSame(127, ((int) imagecolorat($image, $x, $y) >> 24) & 0x7F, $file." edge alpha at {$x},{$y}");
                }
            }

            imagedestroy($image);
        }
    }

    /**
     * A launcher may crop a maskable icon to any shape, so the book must stay inside the
     * centred safe zone whose radius is 40 percent of the icon width. The monochrome frame
     * is the book alone on a transparent canvas, so the same reach is measured on its ink
     * and its coverage must stay a silhouette rather than a filled tile.
     *
     * @return array{reach: float, fraction: float}
     */
    private function bookReach(string $file, bool $whiteOnly): array
    {
        $image = imagecreatefrompng(public_path($file));

        $this->assertInstanceOf(\GdImage::class, $image, $file);

        $width = imagesx($image);
        $height = imagesy($image);
        $centreX = $width / 2;
        $centreY = $height / 2;
        $reach = 0.0;
        $inked = 0;

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $rgba = (int) imagecolorat($image, $x, $y);
                $alpha = ($rgba >> 24) & 0x7F;
                $ink = $whiteOnly
                    ? $alpha < 10 && (($rgba >> 16) & 0xFF) > 232 && (($rgba >> 8) & 0xFF) > 232 && ($rgba & 0xFF) > 232
                    : $alpha < 119;

                if ($ink) {
                    $inked++;
                    $reach = max($reach, hypot($x + 0.5 - $centreX, $y + 0.5 - $centreY));
                }
            }
        }

        imagedestroy($image);

        return [
            'reach' => $reach / $width,
            'fraction' => $inked / max(1, $width * $height),
        ];
    }

    public function test_maskable_and_monochrome_books_stay_inside_the_safe_zone(): void
    {
        foreach (['icon-maskable-192.png', 'icon-maskable-512.png'] as $file) {
            $book = $this->bookReach($file, true);

            // The book is found by its white pixels on the opaque maskable tile, and
            // there must be a book there: an all tile icon would pass the reach alone.
            $this->assertGreaterThan(0.01, $book['fraction'], $file.' white book fraction');
            $this->assertLessThanOrEqual(0.40, $book['reach'], $file.' book reach past the 40 percent safe zone');
        }

        $book = $this->bookReach('icon-monochrome-512.png', false);

        $this->assertGreaterThan(0.01, $book['fraction'], 'icon-monochrome-512.png ink fraction');
        $this->assertLessThan(0.20, $book['fraction'], 'icon-monochrome-512.png is a filled square, not a book silhouette');
        $this->assertLessThanOrEqual(0.40, $book['reach'], 'icon-monochrome-512.png ink reach past the 40 percent safe zone');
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
        $frames = [];

        for ($index = 0; $index < $header['count']; $index++) {
            $entry = unpack('Cwidth/Cheight/Ccolours/Creserved/vplanes/vbits/Vlength/Voffset', substr($bytes, 6 + ($index * 16), 16));

            $this->assertIsArray($entry);

            $px = $entry['width'] === 0 ? 256 : $entry['width'];
            $frameBytes = substr($bytes, $entry['offset'], $entry['length']);
            $frame = getimagesizefromstring($frameBytes);

            $this->assertNotFalse($frame, "frame {$index} is not readable");
            $this->assertSame(IMAGETYPE_PNG, $frame[2], "frame {$index} is not a PNG");
            $this->assertSame([$px, $px], [$frame[0], $frame[1]], "frame {$index} size");

            $sizes[] = $px;
            $frames[$px] = $frameBytes;
        }

        $this->assertSame([16, 20, 24, 32, 40, 48, 64, 128, 256], $sizes);

        // The sized PNG favicons are the ICO's own frames, so a browser that takes a PNG
        // link over the ICO gets the same tuned drawing rather than a different reduction.
        foreach ([16, 32, 48] as $px) {
            $this->assertArrayHasKey($px, $frames, "ICO has no {$px} frame");
            $this->assertSame(
                (string) file_get_contents(public_path("favicon-{$px}.png")),
                $frames[$px],
                "ICO {$px} frame is not byte-identical to favicon-{$px}.png",
            );
        }
    }
}
