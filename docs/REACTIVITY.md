# Reactivity in Papyrus

Papyrus is a server-rendered Laravel and Livewire application that runs in two shapes: a Docker
stack (FrankenPHP, a queue worker and Suwayomi) and a packaged desktop install on Windows and
macOS. Any reactivity model has to work cleanly in both without adding operational burden to
self-hosters or the desktop launcher.

## Strategy

Papyrus separates reactivity into two distinct cases: **user-initiated clicks** and **background
worker progress**.

### 1. Optimistic UI for user-initiated clicks

For fast, reversible, single-item toggles where the reader expects immediate feedback, the browser
applies the next visual state on click before the Livewire round-trip finishes:

- **Star rating** (`<x-rating.stars>`): updates `--rating` and `aria-checked` immediately (including
  clicking the currently selected star to clear).
- **Chapter read/unread toggle** on the series page (`data-test="read-toggle"`): flips `aria-pressed`,
  the indicator styling and the chapter title strikethrough immediately.
- **Series preference toggles** on the series page (`In library` / `Add to library`, `Favourite`,
  `Read later`): flips `aria-pressed` and button appearance immediately.

The contract for every optimistic control is strict:

1. **Progressive enhancement.** The underlying `wire:click` stays untouched. If the script never
   loads, every control works normally over a standard Livewire request.
2. **Server remains the source of truth.** When the Livewire response lands, Livewire's DOM morph
   replaces the optimistic state with whatever the server rendered (including derived counts,
   timestamps or bulk actions such as "Mark all read").
3. **Rollback on failure.** If the Livewire request fails (network drop, 500, validation error),
   a `Livewire.hook('request', ...)` failure handler restores the pre-click DOM snapshot so the
   interface never lies about persisted state.

Actions that are **not** made optimistic:

- Destructive actions (removing a cover, clearing history, deleting data).
- Actions that launch background jobs or navigate (downloads, imports, migrations, backups).
- Multi-item bulk mutations where the server computes the final state across many rows.

### 2. Conditional, viewport-aware polling (`wire:poll.*.visible`) for background work

Background jobs (backup runs, restores, exports, library checks, AniList imports, backup imports,
cross-source search, migrations and series chapter fetches) report progress into the database or
cache from the queue worker. The browser watches them with `wire:poll` under three rules:

1. **Conditional.** Every poll directive is gated on active work (`$this->shouldPoll()`,
   `$progress['running']`, `$this->fetchingSeries`, etc.). An idle page does not poll.
2. **Attached to visible progress markup.** The directive sits on the element rendering the live
   progress block, never on an empty placeholder `<div>`. Unmounting the block when the run settles
   stops the poll automatically.
3. **Viewport-aware (`.visible`).** Every `wire:poll` directive includes the `.visible` modifier
   (for example `wire:poll.3s.visible`). Livewire pauses polling whenever the progress element is
   scrolled out of the viewport or hidden, in addition to Livewire's default background-tab
   throttling (which skips 95% of ticks while the tab is hidden).

## Alternatives considered

### WebSockets (Laravel Reverb / Pusher / Soketi)

- **Strengths:** True sub-second server push from queue workers without polling requests; scales
  cleanly across many concurrent open tabs.
- **Why not chosen as the default:** Introduces a new long-running daemon (`php artisan reverb:start`)
  that must be supervised in Docker Compose, `composer dev` and the Windows/macOS desktop launcher.
  Self-hosters also have to configure WebSocket upgrade routing (or a second port) in their reverse
  proxy plus Reverb app credentials in `.env`. Because Papyrus pages are idle most of the time and
  most installs serve a single reader or a small household, the operational surface outweighs the
  benefit.
- **When to revisit:** If Papyrus later targets larger shared servers with many concurrent readers
  watching live downloads or imports, Reverb can be added as an optional `BROADCAST_CONNECTION`
  driver that falls back to `wire:poll.*.visible` when broadcasting is not configured.

### Server-Sent Events (`EventSource` / SSE) and FrankenPHP Mercure

- **Strengths:** One-way server-to-browser push over standard HTTP with no WebSocket upgrade rules.
  In Docker, FrankenPHP ships with a built-in Mercure hub that fans out SSE without holding PHP
  workers open.
- **Why not chosen:** A plain Laravel SSE endpoint holds a PHP worker process/thread open per
  connected tab, which quickly exhausts a small worker pool if a reader keeps several tabs open.
  Mercure avoids that in Docker, but is not available in the standalone desktop PHP runtime, which
  would split the app into two different live-update paths.

### Long polling

- **Strengths:** Plain HTTP, works through any proxy.
- **Why not chosen:** Shares the same PHP-worker-pinning downside as naive SSE while adding extra
  request setup/teardown overhead.

### Livewire `wire:stream`

- **Strengths:** Built into Livewire with zero extra infrastructure.
- **Why not chosen:** Only streams chunks within a single synchronous HTTP request. Papyrus's
  long-running work runs asynchronously on the queue worker, so `wire:stream` cannot observe it.

## Files

- `resources/views/partials/behaviors.blade.php` implements the optimistic click handler and
  Livewire rollback hook.
- `resources/css/app.css` styles optimistic pressed states while a Livewire toggle is in flight.
- `resources/views/components/rating/stars.blade.php` and `resources/views/pages/⚡series.blade.php`
  wire the `data-optimistic-*` attributes onto high-frequency controls.
- `resources/views/pages/settings/⚡backups.blade.php`, `⚡connections.blade.php`,
  `⚡import.blade.php`, `resources/views/pages/⚡library.blade.php`, `⚡migrate-sources.blade.php`,
  `⚡migrate.blade.php`, `⚡search.blade.php` and `⚡series.blade.php` use `.visible` on all
  `wire:poll` directives.
