<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ReactivityTest extends TestCase
{
    public function test_every_wire_poll_directive_uses_the_visible_modifier(): void
    {
        $views = File::allFiles(resource_path('views'));
        $missingVisible = [];

        foreach ($views as $file) {
            $contents = $file->getContents();

            if (! preg_match_all('/\bwire:poll(?:\.[A-Za-z0-9_{}$:\/\s-]+)*/', $contents, $matches)) {
                continue;
            }

            foreach ($matches[0] as $directive) {
                $clean = rtrim($directive);

                // Ignore prose mentions in Blade/PHP comments like `wire:poll` without modifiers.
                if ($clean === 'wire:poll') {
                    continue;
                }

                if (! str_contains($clean, '.visible')) {
                    $missingVisible[] = $file->getRelativePathname().': '.$clean;
                }
            }
        }

        $this->assertSame(
            [],
            $missingVisible,
            'Every active wire:poll directive must include .visible so off-screen progress blocks pause polling.',
        );
    }

    public function test_behaviors_partial_wires_optimistic_handlers_and_rollback_hook(): void
    {
        $behaviors = File::get(resource_path('views/partials/behaviors.blade.php'));

        $this->assertStringContainsString(
            'data-optimistic-toggle',
            $behaviors,
            'behaviors.blade.php must handle optimistic binary toggles.',
        );
        $this->assertStringContainsString(
            'data-optimistic-read-toggle',
            $behaviors,
            'behaviors.blade.php must handle optimistic chapter read toggles.',
        );
        $this->assertStringContainsString(
            'data-rating-value',
            $behaviors,
            'behaviors.blade.php must handle optimistic star rating clicks.',
        );
        $this->assertStringContainsString(
            "Livewire.hook('request'",
            $behaviors,
            'behaviors.blade.php must roll back optimistic DOM changes when a Livewire request fails.',
        );
    }

    public function test_series_and_rating_views_expose_optimistic_attributes(): void
    {
        $series = File::get(resource_path('views/pages/⚡series.blade.php'));
        $stars = File::get(resource_path('views/components/rating/stars.blade.php'));

        $this->assertStringContainsString(
            'data-optimistic-toggle',
            $series,
            'Series preference buttons must opt into optimistic toggling.',
        );
        $this->assertStringContainsString(
            'data-optimistic-read-row',
            $series,
            'Chapter rows must expose data-optimistic-read-row for instant read/unread feedback.',
        );
        $this->assertStringContainsString(
            'data-optimistic-read-toggle',
            $series,
            'Chapter read toggle buttons must expose data-optimistic-read-toggle.',
        );
        $this->assertStringContainsString(
            'data-rating-value="{{ $star }}"',
            $stars,
            'Rating stars must expose their numeric value for optimistic updates.',
        );
    }
}
