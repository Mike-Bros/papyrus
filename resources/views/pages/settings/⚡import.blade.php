<?php

use App\Import\ImportUploads;
use App\Jobs\RunBackupImport;
use App\Models\ExtensionStore;
use App\Models\ImportRun;
use App\Support\Duration;
use App\Support\UploadLimit;
use App\Suwayomi\ExtensionManager;
use Flux\Flux;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

new class extends Component
{
    /**
     * The browser tab follows the selected language.
     *
     * `#[Title]` is a PHP attribute and cannot call `__()`.
     */
    public function render(): \Illuminate\View\View
    {
        return $this->view()->title(__('Import a backup'));
    }

    use WithFileUploads;

    /**
     * A backup dropped onto the page, or null.
     *
     * Whether an upload works depends on the server receiving it. The packaged install
     * ships 256M, which takes a measured 41MB Tachimanga backup, but a development PHP
     * can be much smaller and the reader cannot see an ini from here. {@see uploadCeiling()}
     * reports the real number, and {@see uploadCeilingSentence()} says what to do with a
     * file that passes it rather than letting the reader find out from a failed request.
     */
    public ?TemporaryUploadedFile $backup = null;

    /**
     * A file already sitting on the server, for when it is too large to send.
     *
     * A path and not a file picker. There is no way to hand a browser a server-side path, and
     * the alternative of streaming the file in chunks costs more than it is worth for
     * something a reader does once.
     */
    public string $path = '';

    /**
     * Stop after this many series, for a trial run.
     *
     * Zero means all of them. Offered because the whole run is about eleven minutes of
     * upstream calls and a reader should be able to see the shape of the result before
     * spending that.
     */
    public int $limit = 0;

    public bool $installExtensions = true;

    /**
     * The stores the reader ticked on a review, as ids.
     *
     * Starts empty on every review, deliberately. The earlier flow had one checkbox that
     * installed everything the backup named, and its default was on; a review whose boxes
     * arrived pre-ticked would be the same decision wearing a longer sentence.
     *
     * @var array<int, int|string>
     */
    public array $selectedStoreIds = [];

    /**
     * Whether the reader has answered a review and a worker is expected to pick it up.
     *
     * A review sits in `awaiting` until the worker claims it, so polling cannot be driven by
     * state alone: that would either stop before the claim or run for ever while the reader
     * thinks. This flag is the difference between "waiting for the reader" and "waiting for
     * the worker".
     */
    public bool $reviewSubmitted = false;

    /**
     * Read the file and report, writing nothing.
     *
     * On by default, deliberately. The first thing a reader does with an unfamiliar app is
     * point it at their real library and hope, and the answer to "what is in this file and
     * what would happen" costs seconds. Turning it off is one click.
     */
    public bool $inspectOnly = true;

    /**
     * Re-apply everything, ignoring what the ledger remembers.
     *
     * A recovery, not a normal mode. The ledger records a fingerprint of what each series
     * would be written as, which describes the file rather than what a given version of
     * this importer managed to do with it. So after a fix to the importer, a plain re-run
     * sees the same fingerprints and skips everything, and the only way to pick up what the
     * old version missed is to say so.
     *
     * Every write is forward only, so this can add and cannot take anything away.
     */
    public bool $force = false;

    /**
     * Whether to keep watching after a dispatch.
     *
     * Separate from whether a run exists, because of the gap between the two. The button
     * presses, the job is queued, and the run row is only created once a worker picks the job
     * up. For that gap and, on a server with no worker, forever, there is nothing in
     * `import_runs` to look at. Measured: pressing Inspect showed the toast and then never
     * showed the result, because the page re-rendered on click with no run to render and
     * nothing asked it to look again.
     */
    public bool $polling = false;

    /**
     * The newest run id before this dispatch, so the new run can be told apart from history.
     *
     * The job creates its run row when a worker picks it up, which is after the page has
     * already re-rendered. Without this floor the page would look at the newest row, find the
     * previous finished run, and stop watching before the new one existed. Measured: choosing
     * a backup and pressing Inspect showed no modal and no result at all.
     */
    public ?int $runFloorId = null;

    /**
     * The name of the file just chosen, shown while its run row does not exist yet.
     */
    public ?string $startedFileName = null;

    /**
     * How long a job may sit before the page says nobody is running the queue.
     *
     * Short enough that a reader watching a button that did nothing gets an answer, long
     * enough that a worker busy on an eleven minute import is not accused of being dead.
     */
    public const QUEUE_WAIT_SECONDS = 30;

    /**
     * How long a run may go without touching its row before the page says something.
     *
     * Generous, because a run legitimately goes quiet. Installing 31 extensions is minutes of
     * upstream work that reports once at the start and once at the end, and a threshold that
     * fired during it would train a reader to ignore the warning that matters.
     */
    public const STUCK_SECONDS = 300;

    public function start(): void
    {
        $originalName = $this->backup?->getClientOriginalName();
        $path = $this->resolvePath();

        if ($path === null) {
            return;
        }

        /*
         * A reader who asked for extensions, and not only an inspection, gets a review before
         * anything installs. Every other combination keeps the behaviour it had: an inspection
         * reads and reports, and an import with extensions off writes the library without
         * touching the extension list.
         */
        $survey = ! $this->inspectOnly && $this->installExtensions;

        /*
         * The run row is created by the worker, not by this request. Remember the newest id
         * before dispatch, or the first poll finds the previous run and stops watching.
         */
        $floor = (int) (ImportRun::query()->forUser(auth()->id())->max('id') ?? 0);

        RunBackupImport::dispatch(
            userId: (int) auth()->id(),
            path: $path,
            limit: max(0, $this->limit),
            installExtensions: $this->installExtensions,
            inspectOnly: $this->inspectOnly,
            force: $this->force,
            originalName: $originalName,
            surveyForConfirmation: $survey,
        );

        $this->runFloorId = $floor;
        $this->startedFileName = $originalName !== null && trim($originalName) !== ''
            ? basename(str_replace('\\', '/', $originalName))
            : basename($path);
        $this->modalRunId = null;
        $this->modalOpen = true;
        $this->polling = true;
        $this->reviewSubmitted = false;
        $this->selectedStoreIds = [];

        Flux::toast(
            text: match (true) {
                $this->inspectOnly => __('Reading the file. The result is below in a moment.'),
                $survey => __('Reading the file. Nothing is installed until you have seen what it needs and chosen the stores you trust.'),
                default => __('Import started. This takes about ten minutes for a large library.'),
            },
            heading: match (true) {
                $this->inspectOnly => __('Inspecting'),
                $survey => __('Checking what it needs'),
                default => __('Started'),
            },
            variant: 'success',
        );

        /*
         * The upload is consumed by the job, so it cannot be left on the component or the next
         * render would try to keep a file that no longer exists. The path is cleared for the
         * same reason: dispatching the same file twice by accident is a reader pressing the
         * button twice, and the second run re-reads the whole backup for nothing.
         */
        $this->reset('backup', 'path');

        $this->dispatch('open-import-run');
    }

    /**
     * Whether the page should keep asking the server what is happening.
     *
     * True after a dispatch until a run reaches a finished state. False once one has, which is
     * how the poll stops rather than running forever, and false before any dispatch, so a page
     * a reader is only reading costs nothing.
     */
    public function shouldPoll(): bool
    {
        if (! $this->polling) {
            return false;
        }

        $run = $this->modalRun();

        // No run yet. The job is queued and has not been picked up, which is the gap that
        // hid the inspect result, and on a server with no worker it is permanent.
        if ($run === null) {
            return true;
        }

        if ($run->state === ImportRun::RUNNING && ! $this->abandoned($run)) {
            return true;
        }

        /*
         * A confirmation is dispatched before the worker claims the row, so for a moment the
         * run still reads `awaiting`. Polling through that gap is what carries the modal from
         * the review to the progress it starts. An unanswered review does not poll: it is
         * waiting for the reader, not for a worker.
         */
        return $run->state === ImportRun::AWAITING_CONFIRMATION && $this->reviewSubmitted;
    }

    /**
     * Whether this server runs queued work inside the request that dispatched it.
     *
     * `sync` is what a fresh Laravel install ships with, and it is fine for a check that takes
     * 361ms and catastrophic for an import of 1,277 series that takes eleven minutes: the
     * browser request hangs until something upstream gives up, and the reader sees a page that
     * stopped responding rather than a page that told them anything.
     *
     * Said plainly, before anything is started, because the alternative is finding out with a
     * real library and an hour of waiting.
     */
    public function queueIsInline(): bool
    {
        return config('queue.default') === 'sync';
    }

    /**
     * Whether an import is sitting in the queue with nothing processing it.
     *
     * The direct version of the question {@see stuck()} answers indirectly. `stuck()` needs a
     * run row to have gone quiet, and the one case that matters most has no run row at all:
     * the job was queued and no worker ever started, so nothing was ever created to observe.
     * This looks in the queue instead, and only concludes that when no run is actually going,
     * so a worker busy on a long import is never accused of being dead.
     *
     * Null when the queue is not the database one, because there is no table to read and a
     * `sync` queue has already run the job by the time this is called anyway.
     */
    public function queueStalled(): bool
    {
        if (! $this->polling) {
            return false;
        }

        /*
         * A run that is going means a worker is demonstrably working.
         *
         * Without this the page would accuse a healthy worker of being dead every time it
         * looked: an import holds a worker for eleven minutes, and throughout that the app
         * keeps queueing other work behind it, so the `jobs` table is never empty and never
         * young. The check for "this run is alive and has been heard from recently" is the
         * only honest evidence that somebody is doing the work.
         */
        $run = $this->modalRun();

        if ($run !== null && $run->state === ImportRun::RUNNING && ! $this->abandoned($run)) {
            return false;
        }

        if (config('queue.default') !== 'database' || ! Schema::hasTable('jobs')) {
            return false;
        }

        /*
         * An integer, not a Carbon.
         *
         * `created_at` on the `jobs` table is an integer epoch column. Passing a Carbon here
         * makes the query builder bind it as a datetime *string*, and SQLite sorts by storage
         * class, so every integer compares less than every string. The condition was therefore
         * true for every row in the table, whatever its age. Measured: a test asserting that a
         * job queued a moment ago was not yet abandoned, which the condition said was true.
         *
         * The same reason `useDatabase` reads `$job->created_at` rather than trusting a date.
         */
        return DB::table('jobs')
            ->where('created_at', '<', now()->subSeconds(self::QUEUE_WAIT_SECONDS)->getTimestamp())
            ->exists();
    }

    /**
     * Where the file the reader chose actually is.
     *
     * Returns null after showing the reader why, rather than throwing: a form that reports its
     * own mistake in place is the whole point of a form.
     */
    private function resolvePath(): ?string
    {
        if ($this->backup !== null) {
            if ($this->exceedsUploadCeiling($this->backup->getSize())) {
                Flux::toast(
                    text: $this->uploadCeilingSentence(),
                    heading: __('That file is too large to send'),
                    variant: 'danger',
                );

                return null;
            }

            $stored = $this->backup->store('imports', 'local');

            if ($stored === false) {
                Flux::toast(
                    text: $this->uploadCeilingSentence(),
                    heading: __('The file was not stored'),
                    variant: 'danger',
                );

                return null;
            }

            /*
             * An absolute path, because the importer is handed one and the job holds it for
             * eleven minutes. The disk resolves it, rather than this page guessing the
             * directory: the `local` disk's root is `storage/app/private`, not `storage/app`,
             * and a path built from the wrong one made every uploaded backup a refusal before
             * a byte was read. Measured on the installed app.
             */
            return Storage::disk('local')->path($stored);
        }

        $given = trim($this->path);

        if ($given === '') {
            Flux::toast(
                text: __('Choose a backup file, or give the path of one on the server.'),
                heading: __('Nothing to import'),
                variant: 'danger',
            );

            return null;
        }

        /*
         * The path names a file on the process that reads it, so it is an install-wide
         * capability rather than a reader one. This check is before the file test on
         * purpose: whether a file exists is itself information about the server, and a
         * reader outside the owner should learn neither.
         */
        if (Gate::denies('manage-install')) {
            Flux::toast(
                text: __('Only the person who owns this server can import a file that is already on it. Choose the backup file above instead.'),
                heading: __('That path cannot be used'),
                variant: 'danger',
            );

            return null;
        }

        if (! is_file($given) || ! is_readable($given)) {
            /*
             * The name and not the path. The reader already knows what they typed, and the
             * refusal may be shown on a shared screen; the rest of the path says where this
             * server keeps things, which is not the reader's business.
             */
            Flux::toast(
                text: __('There is no readable file named :name on this server.', ['name' => basename(str_replace('\\', '/', $given))]),
                heading: __('Nothing to import'),
                variant: 'danger',
            );

            return null;
        }

        return realpath($given) ?: $given;
    }

    /**
     * The run this reader is watching, if any.
     *
     * The most recent run rather than a filtered one, because a reader who pressed the button
     * and watched nothing happen should be shown the run that is sitting there rather than an
     * empty state implying there was never a run.
     */
    #[Computed]
    public function activeRun(): ?ImportRun
    {
        return $this->runs()->first();
    }

    /**
     * Whether the details modal is open.
     */
    public bool $modalOpen = false;

    /**
     * The run the open modal is showing, by id.
     */
    public ?int $modalRunId = null;

    public function openRunModal(int $runId): void
    {
        $this->modalRunId = $runId;
        $this->modalOpen = true;
        $this->reviewSubmitted = false;
        $this->selectedStoreIds = [];

        $run = ImportRun::query()->forUser(auth()->id())->find($runId);
        $this->polling = $run !== null
            && $run->state === ImportRun::RUNNING
            && ! $this->abandoned($run);

        $this->dispatch('open-import-run');
    }

    public function openImportRunModal(int $runId): void
    {
        $this->openRunModal($runId);
    }

    public function closeRunModal(): void
    {
        $this->modalOpen = false;
        $this->modalRunId = null;
        $this->polling = false;
        $this->reviewSubmitted = false;
        $this->selectedStoreIds = [];
        $this->runFloorId = null;
        $this->startedFileName = null;
    }

    public function closeImportRunModal(): void
    {
        $this->closeRunModal();
    }

    /**
     * Trust the ticked stores, then continue the reviewed run with the install enabled.
     *
     * The ticked ids are narrowed against the review payload before anything is written. A
     * crafted request can add an id to the Livewire property; it cannot add one to the review,
     * so a store this review did not name is ignored rather than trusted by a page action.
     */
    public function confirmImport(): void
    {
        $run = $this->awaitingReview();

        if ($run === null) {
            return;
        }

        $this->recordAgreedTrust($run);
        $this->continueReviewedRun($run, installExtensions: true);

        Flux::toast(
            text: __('Import started. The stores you ticked are recorded as trusted.'),
            heading: __('Started'),
            variant: 'success',
        );
    }

    /**
     * Import the library without installing or trusting anything.
     */
    public function importWithoutExtensions(): void
    {
        $run = $this->awaitingReview();

        if ($run === null) {
            return;
        }

        $this->continueReviewedRun($run, installExtensions: false);

        Flux::toast(
            text: __('Import started without installing extensions.'),
            heading: __('Started'),
            variant: 'success',
        );
    }

    /**
     * Close the review without importing, and remove the file it was holding.
     */
    public function discardReview(): void
    {
        $run = $this->awaitingReview();

        if ($run === null) {
            return;
        }

        $path = $run->file_path;

        /*
         * The note stays null so summary() renders the sentence from the DECLINED state
         * at display time. The locale is configuration (APP_LOCALE), not a column on the
         * row, so a sentence stored here would keep the language of the run that wrote
         * it even after the install's locale changed.
         */
        $claimed = ImportRun::query()
            ->forUser(auth()->id())
            ->whereKey($run->id)
            ->where('state', ImportRun::AWAITING_CONFIRMATION)
            ->update([
                'state' => ImportRun::DECLINED,
                'file_path' => null,
                'finished_at' => now(),
                'progress_note' => null,
            ]);

        if ($claimed !== 1) {
            // Another tab answered it first. Show whatever it became rather than pretending.
            $this->polling = false;
            $this->reviewSubmitted = false;

            return;
        }

        app(ImportUploads::class)->forget($path);

        $this->closeRunModal();

        Flux::toast(
            text: __('The review was discarded and any stored upload was removed.'),
            heading: __('Discarded'),
            variant: 'success',
        );
    }

    /**
     * The run the open modal is showing, only when it is still waiting for an answer.
     *
     * Scoped to this reader by the query, so a modal id supplied from a crafted request cannot
     * answer somebody else's review.
     */
    private function awaitingReview(): ?ImportRun
    {
        $run = $this->modalRun();

        if ($run === null || ! $run->isAwaitingConfirmation() || $run->file_path === null) {
            return null;
        }

        return $run;
    }

    /**
     * Dispatch the import for a reviewed run, reusing its row.
     *
     * The path, limit and force come from the row, never from the request. Ticking happened
     * before this, but the install reads trust from the database again when it runs, so a
     * revoked or unticked store cannot ride a stale decision through.
     */
    private function continueReviewedRun(ImportRun $run, bool $installExtensions): void
    {
        $review = $run->review ?? [];

        RunBackupImport::dispatch(
            userId: (int) auth()->id(),
            path: (string) $run->file_path,
            limit: (int) ($review['limit'] ?? 0),
            installExtensions: $installExtensions,
            force: (bool) ($review['force'] ?? false),
            originalName: $run->file_name,
            reuseRunId: $run->id,
        );

        $this->modalRunId = $run->id;
        $this->modalOpen = true;
        $this->runFloorId = null;
        $this->startedFileName = null;
        $this->polling = true;
        $this->reviewSubmitted = true;
        $this->selectedStoreIds = [];
    }

    /**
     * Record trust for the stores the reader ticked, and only those the review named.
     */
    private function recordAgreedTrust(ImportRun $run): void
    {
        $review = $run->review ?? [];

        $named = collect($review['stores'] ?? [])
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $chosen = array_values(array_unique(array_map('intval', $this->selectedStoreIds)));
        $chosen = array_values(array_intersect($chosen, $named));

        if ($chosen === []) {
            return;
        }

        $user = auth()->user();

        if ($user === null) {
            return;
        }

        $manager = app(ExtensionManager::class);

        foreach (ExtensionStore::query()->whereKey($chosen)->get() as $store) {
            $manager->trust($user, $store);
        }
    }

    /**
     * The run the open modal is showing.
     *
     * A run id when the reader opened one from the list. No id yet when the modal was
     * opened by the button: the worker has not created the row, so the first run newer
     * than the floor recorded at dispatch is the one being watched. Falling back to the
     * newest run instead would show the previous import and stop polling too early.
     */
    #[Computed]
    public function modalRun(): ?ImportRun
    {
        if (! $this->modalOpen) {
            return null;
        }

        if ($this->modalRunId !== null) {
            return ImportRun::query()->forUser(auth()->id())->find($this->modalRunId);
        }

        if ($this->runFloorId === null) {
            return null;
        }

        return ImportRun::query()
            ->forUser(auth()->id())
            ->where('id', '>', $this->runFloorId)
            ->latest('id')
            ->first();
    }

    public function modalRunIsRunning(): bool
    {
        $run = $this->modalRun();

        if ($run === null) {
            return false;
        }

        return $run->state === ImportRun::RUNNING && ! $this->abandoned($run);
    }

    /**
     * Every run this reader has made, newest first.
     */
    #[Computed]
    public function runs(): Collection
    {
        return ImportRun::query()->forUser(auth()->id())->latest('id')->limit(20)->get();
    }

    /**
     * Whether the newest run is going and has stopped visibly moving.
     *
     * The check the Check button needed and did not have. A run dispatched to a queue nobody
     * is serving never starts, so it sits in `running` forever and a page that only watched
     * state would show a spinner that means nothing. This is the one place a reader is told
     * the truth about it, and it names the command rather than just going red.
     */
    #[Computed]
    public function stuck(): bool
    {
        $run = $this->activeRun();

        if ($run === null || $run->state !== ImportRun::RUNNING) {
            return false;
        }

        return $run->updated_at->diffInSeconds(now()) > self::STUCK_SECONDS;
    }

    /**
     * Whether a run says it is running and has not been heard from in far too long.
     *
     * Not the same question as {@see stuck()}, and deliberately broader. `RunBackupImport`
     * marks its own run `failed` when it catches a throw, but a worker killed at its timeout,
     * an out of memory kill, or a machine that went down all leave the row reading `running`
     * with nothing behind it. Those are not recoverable from inside the process, because
     * there is no longer a process. So the page treats silence as the end of the run, whatever
     * caused it, rather than repeating a claim that is no longer true.
     *
     * This is also what stops the history from accumulating rows that claim to be working
     * forever. One was already there: an import that had been dispatched and died an hour
     * before, still shown as running with the note it had written when it started.
     */
    public function abandoned(ImportRun $run): bool
    {
        return $run->state === ImportRun::RUNNING
            && $run->updated_at->diffInSeconds(now()) > self::STUCK_SECONDS;
    }

    /**
     * How long the run took, or has taken so far.
     *
     * The line used to measure to `now()` on every render, so a finished run's
     * clock kept climbing for as long as the modal stayed open. A run that
     * finished in ten minutes read twenty-six an hour later, which is exactly
     * the kind of number a reader would report as the import being slow. A
     * finished run is measured to `finished_at` instead.
     */
    public function elapsed(ImportRun $run): string
    {
        if ($run->started_at === null) {
            return Duration::forHumans(0);
        }

        return Duration::forHumans((int) $run->started_at->diffInSeconds($run->finished_at ?? now()));
    }

    /**
     * The largest file this server will accept, in bytes, or null when it will not accept any.
     *
     * `post_max_size` binds before `upload_max_filesize`, so it is the one that decides whether
     * a request arrives at all. {@see UploadLimit} takes the smaller of the two, which is the
     * only answer that matches what a reader experiences: the error they get is about the
     * smaller one. The same class feeds Livewire's temporary upload rule, so the number this
     * page prints and the number that lets the file through cannot drift apart.
     */
    public function uploadCeiling(): ?int
    {
        $smallest = UploadLimit::bytes();

        return $smallest > 0 ? $smallest : null;
    }

    private function exceedsUploadCeiling(?int $bytes): bool
    {
        $ceiling = $this->uploadCeiling();

        return $ceiling !== null && $bytes !== null && $bytes > $ceiling;
    }

    private function uploadCeilingSentence(): string
    {
        return __(
            'This server accepts uploads up to :size. A larger backup can stay on the server and be given by its path below.',
            ['size' => $this->humanBytes($this->uploadCeiling())],
        );
    }

    private function humanBytes(?int $bytes): string
    {
        if ($bytes === null) {
            return __('unknown');
        }

        $units = ['B', 'KB', 'MB', 'GB'];
        $value = (float) $bytes;
        $unit = 0;

        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }

        return round($value, $value < 10 && $unit > 0 ? 1 : 0).' '.$units[$unit];
    }

    /**
     * How far through a run is, as a percentage, or null when it cannot be known.
     *
     * Null rather than zero when the total is not known yet, because a bar at 0% and a bar at
     * an unknown position are different claims and only one of them is true.
     */
    public function percent(ImportRun $run): ?int
    {
        $total = $run->library_series;

        if ($total === null || $total === 0) {
            return null;
        }

        return (int) min(100, round($run->series_processed / $total * 100));
    }

    /**
     * Whether a run only read the file rather than importing it.
     *
     * `library_series` alone was the discriminator, and it stopped being one when inspect
     * began storing the library count it had just measured. Measured on the installed app:
     * an inspect of the real 41MB file wrote `library_series = 1277`, so the page called it an
     * import, ticked all four import checkpoints, and said "0 series imported" about a file
     * holding 40,160 read chapters.
     *
     * An inspect never processes or applies a series, so every one of those counters stays at
     * zero. A real import always leaves at least one of them non-zero: a written series, an
     * unchanged one, one filed without a source, one not found, or a missing source. The null
     * case is the older inspect shape, which never reached a library count at all.
     */
    public function wasInspection(ImportRun $run): bool
    {
        if ($run->state !== ImportRun::COMPLETE) {
            return false;
        }

        if ($run->library_series === null) {
            return true;
        }

        return $run->series_processed === 0
            && $run->applied === 0
            && $run->unchanged === 0
            && $run->filed_without_source === 0
            && $run->not_found === 0
            && $run->sources_missing === 0;
    }

    /**
     * The shape of a run's result, in the same counts the command prints.
     *
     * One method for the live run and the ones already finished, because two sets of wording
     * for the same import is how a reader ends up believing the older one is wrong.
     */
    public function summary(ImportRun $run): string
    {
        return match (true) {
            $this->abandoned($run) => __('This run stopped without finishing. Nothing after its last line was applied, and running the import again costs nothing for what it already did.'),
            $run->state === ImportRun::REFUSED, $run->state === ImportRun::FAILED => (string) ($run->refusal_reason ?? __('No reason recorded.')),
            $run->state === ImportRun::RUNNING => (string) ($run->progress_note ?? __('Starting.')),
            $run->state === ImportRun::AWAITING_CONFIRMATION => (string) ($run->progress_note ?? __('This review is waiting for you to choose which stores to trust.')),
            $run->state === ImportRun::DECLINED => (string) ($run->progress_note ?? __('You discarded this review without importing the file.')),
            $run->state === ImportRun::EXPIRED => (string) ($run->progress_note ?? __('This review expired before it was answered, and any stored upload was removed.')),
            /*
             * An inspect, not an import.
             *
             * Falling through to the counts said "0 series imported, 0 already up to date, 0
             * with no source" for a run that had just described a 1,277 series library in
             * full. Every number was true and the sentence was worthless, because a reader who
             * pressed Inspect asked what is in the file and that answer was sitting one field
             * away, unused.
             */
            $this->wasInspection($run) => (string) ($run->progress_note ?? __('The file was read and nothing needed reporting.')),
            default => $this->resultSentence($run),
        };
    }

    /**
     * The run's result, with every series accounted for.
     *
     * Measured on the installed app with the real 41MB backup: the run walked 1,277 series
     * and the sentence said "667 series imported, 0 already up to date, 55 with no source".
     * The 55 was the number filed without an installed source, not the number that could not
     * be imported, and the 555 series that were not found, sat on missing sources, could not
     * be reached, or failed were absent from the sentence. A result that adds up to less than
     * the library is how a reader concludes the rest was dropped.
     *
     * The last group is derived rather than stored: the run row has no column for sources it
     * could not reach or for series that raised, and an older row still has to add up.
     */
    private function resultSentence(ImportRun $run): string
    {
        $imported = (int) $run->applied;
        $unchanged = (int) $run->unchanged;
        $notFound = (int) $run->not_found;
        $missingSources = (int) $run->series_on_missing_sources;
        $ambiguous = (int) $run->ambiguous;

        /*
         * `series_processed` is the number walked, which is smaller than the library when a
         * reader asked for a trial run. Rows written before that column existed carry 0, so
         * fall back to the library count they do carry.
         */
        $total = (int) $run->series_processed;

        if ($total === 0) {
            $total = (int) ($run->library_series ?? 0);
        }

        $didNotComeAcross = max(0, $total - $imported - $unchanged);
        $unexplained = max(0, $didNotComeAcross - $notFound - $missingSources - $ambiguous);

        $sentence = __(':count series imported, :unchanged already up to date.', [
            'count' => Number::format($imported),
            'unchanged' => Number::format($unchanged),
        ]);

        $reasons = [];

        if ($notFound > 0) {
            $reasons[] = __(':count not found', ['count' => Number::format($notFound)]);
        }

        if ($missingSources > 0) {
            $reasons[] = __(':count on sources this server does not have installed', ['count' => Number::format($missingSources)]);
        }

        if ($ambiguous > 0) {
            $reasons[] = __(':count matched more than one series', ['count' => Number::format($ambiguous)]);
        }

        if ($unexplained > 0) {
            $reasons[] = __(':count because of an error', ['count' => Number::format($unexplained)]);
        }

        if ($didNotComeAcross > 0 && $reasons !== []) {
            $sentence .= ' '.__('The other :count did not come across: :reasons.', [
                'count' => Number::format($didNotComeAcross),
                'reasons' => Arr::join($reasons, ', ', __(' and ')),
            ]);
        }

        if ((int) $run->filed_without_source > 0) {
            $sentence .= ' '.trans_choice(
                ':count title was added to your library without its source, so you can find it later.|:count titles were added to your library without their source, so you can find them later.',
                (int) $run->filed_without_source,
                ['count' => Number::format((int) $run->filed_without_source)],
            );
        }

        return $sentence;
    }

    public function badgeColour(ImportRun $run): string
    {
        return match (true) {
            $this->abandoned($run) => 'orange',
            $run->state === ImportRun::COMPLETE => 'green',
            $run->state === ImportRun::RUNNING => 'blue',
            $run->state === ImportRun::FAILED => 'red',
            $run->state === ImportRun::REFUSED => 'orange',
            $run->state === ImportRun::AWAITING_CONFIRMATION => 'amber',
            $run->state === ImportRun::DECLINED => 'zinc',
            $run->state === ImportRun::EXPIRED => 'orange',
            default => 'zinc',
        };
    }

    public function stateLabel(ImportRun $run): string
    {
        return match (true) {
            $this->abandoned($run) => __('Stopped'),
            $run->state === ImportRun::COMPLETE => __('Finished'),
            $run->state === ImportRun::RUNNING => __('Running'),
            $run->state === ImportRun::FAILED => __('Stopped'),
            $run->state === ImportRun::REFUSED => __('Refused'),
            $run->state === ImportRun::AWAITING_CONFIRMATION => __('Needs your answer'),
            $run->state === ImportRun::DECLINED => __('Discarded'),
            $run->state === ImportRun::EXPIRED => __('Expired'),
            default => $run->state,
        };
    }
};
?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading level="2" class="sr-only">{{ __('Import settings') }}</flux:heading>

    <x-pages::settings.layout
        :heading="__('Import')"
        :subheading="__('Bring your library across from another reader app')"
    >
        <div class="my-6 w-full space-y-6">
            {{--
                The inline queue warning.

                Always shown when the queue cannot do background work, because unlike the stall
                warning this one is a standing property of the server rather than something
                that happened, and pressing the button is what triggers it.
            --}}
            @if ($this->queueIsInline())
                <flux:callout variant="warning" icon="exclamation-triangle">
                    <x-slot name="heading">{{ __('Imports need a worker on this server') }}</x-slot>

                    {{ __('A large import can take about ten minutes because it reads from other sites. Without a worker, the browser request will probably time out and make the import look broken, even if it keeps running out of sight.') }}

                    <code class="mt-2 block font-mono text-sm">QUEUE_CONNECTION=database</code>

                    {{ __('Set this in your .env, then run a worker alongside the site:') }}

                    <code class="mt-2 block font-mono text-sm">php artisan queue:work</code>
                </flux:callout>
            @endif

            {{--
                The queue warning.

                Only when a run is actually stalled, rather than always, because on a server with
                a worker running it would be a permanent banner about a problem nobody has. The
                text names the command because the reader looking at this is the one who has to
                decide how their server is run.

                Two ways to be stuck, and they are not the same. `queueStalled` is the import
                queued with no worker, so there is no run row to show at all. `stuck` is a run
                that started and went quiet.
            --}}
            @if ($this->queueStalled() || $this->stuck)
                <flux:callout variant="danger" icon="exclamation-triangle">
                    <x-slot name="heading">{{ __('This import is waiting') }}</x-slot>

                    @if ($this->queueStalled())
                        {{ __('It is waiting in the queue because no worker has picked it up yet.') }}
                    @else
                        {{ __('It started and then stopped reporting progress. The worker may have stopped, and nothing after its last update was applied.') }}
                    @endif

                    {{--
                        A plain element rather than a component. There is no code component in
                        the set this app uses, and inventing one that renders in a test and
                        breaks on the next Flux release is worse than a few lines of markup.
                    --}}
                    <code class="mt-2 block font-mono text-sm">php artisan queue:work</code>

                    {{ __('Run that command in a terminal on the server, then press the button again. Starting the import again will not repeat the work it already finished.') }}
                </flux:callout>
            @endif

            {{--
                How to make the file, before there is a form to give it to.

                The original ask was "how to create the backup on those apps and how to
                import them into our app", and this half was owed. It was held back until
                the importer existed, on the grounds that a link to a guide for a feature
                that does not work is worse than nothing. It works now.

                Two families are read, and they do not carry the same thing. Tachimanga's
                .tmb holds reading time, so the import keeps it. The .tachibk written by
                Mihon, Tachiyomi and Suwayomi holds series and read marks but no duration
                at all, so its copy has to say reading time does not cross.

                The Tachimanga steps are its own, not remembered: Settings -> Backup &
                Restore -> Create Backup, and the file lands in Files -> On My iPhone ->
                Tachimanga -> backups.

                That last line is the reason this section earns its place. Tachimanga is an
                iOS app, and `On My iPhone` is hidden from the Files browser until it is
                revealed, so a reader who did the right thing can still be told they could
                not store a backup, and believe it.
            --}}
            <flux:callout variant="secondary" icon="question-mark-circle">
                <x-slot name="heading">{{ __('Making the backup') }}</x-slot>

                <div class="space-y-3 text-sm">
                    <p>
                        {{ __('Papyrus reads a Tachimanga backup (.tmb), or one from Mihon, Tachiyomi or Suwayomi (.tachibk).') }}
                    </p>

                    <p>
                        {{ __('In Tachimanga, open Settings, then Backup & Restore, then Create Backup.') }}
                    </p>

                    <p>
                        {{ __('The file is written to your phone, not to Papyrus. On iOS it goes to') }}

                        <code class="font-mono text-xs">Files &#8250; On My iPhone &#8250; Tachimanga &#8250; backups</code>

                        {{ __('which iOS hides from the Files app until you tap') }}

                        <code class="font-mono text-xs">...</code>

                        {{ __('at the top of a folder and choose "Show Hidden Files". Look for a file ending in .tmb.') }}
                    </p>

                    <p>
                        {{ __('A .tachibk brings your library and the chapters you have read, but that file does not include how long you read, so reading time stays behind in the app that made it. A Tachimanga .tmb does carry reading time, and Papyrus keeps it beside the reading it records here.') }}
                    </p>

                    <p>
                        @can('manage-install')
                            {{ __('Then send that file here: use the picker below, or if it is too big to upload, copy it onto the server and give its path below.') }}
                        @else
                            {{ __('Then send that file here: use the picker below.') }}
                        @endcan
                    </p>

                    <p class="text-xs text-zinc-500 dark:text-zinc-400">
                        <a
                            href="https://tachimanga.app/help/guides/backups.html"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="underline underline-offset-2 hover:text-vermilion-600 dark:hover:text-vermilion-400"
                        >{{ __('Tachimanga\'s own backup guide') }}</a>
                    </p>
                </div>
            </flux:callout>

            {{-- The form. Two routes in, because no single one works for every backup. --}}
            <flux:card class="space-y-4 p-4">
                <div
                    x-data="{ uploading: false, progress: 0 }"
                    x-on:livewire-upload-start="uploading = true; progress = 0"
                    x-on:livewire-upload-finish="uploading = false"
                    x-on:livewire-upload-error="uploading = false"
                    x-on:livewire-upload-progress="progress = $event.detail.progress"
                >
                    <flux:input
                        label="{{ __('Backup file') }}"
                        type="file"
                        wire:model="backup"
                    />

                    {{--
                        Selection is a 41MB transfer on a real library. Without a line here the
                        page looks identical before and after the file is chosen, which is what
                        a reader saw on the installed app. The second line names the file once
                        Livewire has it.
                    --}}
                    <p
                        class="mt-1 hidden text-xs text-zinc-500 dark:text-zinc-400"
                        x-bind:class="{ hidden: ! uploading }"
                        aria-live="polite"
                    >
                        {{ __('Sending the file') }}
                        <span x-text="progress + '%'"></span>
                    </p>

                    @if ($backup !== null)
                        <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                            {{ __('Ready to inspect') }}:
                            <span class="font-medium">{{ $backup->getClientOriginalName() }}</span>
                        </p>
                    @endif
                </div>

                <p class="-mt-2 text-xs text-zinc-500 dark:text-zinc-400">
                    @if ($this->uploadCeiling() !== null)
                        @can('manage-install')
                            {{ __('This server accepts uploads up to :size. A larger backup can be left on the server and given by path below.', ['size' => $this->humanBytes($this->uploadCeiling())]) }}
                        @else
                            {{ __('This server accepts uploads up to :size.', ['size' => $this->humanBytes($this->uploadCeiling())]) }}
                        @endcan
                    @else
                        {{ __('This server does not limit upload size.') }}
                    @endif
                </p>

                <flux:separator />

                @can('manage-install')
                    <flux:input
                        label="{{ __('Or a file already on this server') }}"
                        wire:model="path"
                        placeholder="{{ __('e.g., /home/you/backups/library.tmb') }}"
                    />
                @else
                    <p class="text-xs text-zinc-500 dark:text-zinc-400">
                        {{ __('Only the person who owns this server can import a file that is already on it. Choose the backup file above instead.') }}
                    </p>
                @endcan

                <flux:input
                    label="{{ __('Stop after this many series, 0 for all of them') }}"
                    type="number"
                    min="0"
                    wire:model="limit"
                    placeholder="0"
                />

                <flux:checkbox
                    label="{{ __('Install the extensions this backup needs') }}"
                    wire:model="installExtensions"
                />

                <p class="-mt-2 text-xs text-amber-700 dark:text-amber-300">
                    {{ __('This box is on by default. Extensions are code that runs inside the manga server with the access that process has. Nothing is installed when you start: you will see the stores this backup needs, with their signing keys, and tick the ones you trust first. Ticking a store records that trust even if the import later fails. If you did not make the backup, clear this box before importing it.') }}
                </p>

                <flux:checkbox
                    label="{{ __('Read the file first and report, without importing') }}"
                    wire:model="inspectOnly"
                />

                <flux:checkbox
                    label="{{ __('Re-apply everything, even if the ledger says it is already here') }}"
                    wire:model="force"
                />

                <p class="-mt-2 text-xs text-zinc-500 dark:text-zinc-400">
                    {{ __('Only for after a bad import. A normal import skips series it has already written, and cannot tell "already written" from "written wrongly".') }}
                </p>

                <flux:button
                    variant="primary"
                    icon="arrow-up-tray"
                    wire:click="start"
                    wire:target="start"
                >
                    {{ $this->inspectOnly ? __('Inspect') : ($this->installExtensions ? __('Review and import') : __('Import without extensions')) }}
                </flux:button>
            </flux:card>

            {{-- The runs already done, as one line each. --}}
            <div class="space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <flux:heading level="3">{{ __('Your imports') }}</flux:heading>

                    @if ($this->activeRun()?->state === ImportRun::RUNNING && ! $this->abandoned($this->activeRun()))
                        <flux:badge size="sm" color="blue" icon="loading">
                            {{ __('Running') }}
                        </flux:badge>
                    @endif
                </div>

                @if ($this->runs()->isEmpty())
                    <p class="text-sm text-zinc-500 dark:text-zinc-400">
                        @if ($this->polling)
                            {{ __('Queued. The file will be read in a moment.') }}
                        @else
                            {{ __('You have not imported anything yet.') }}
                        @endif
                    </p>
                @else
                    <ul class="space-y-2">
                        @foreach ($this->runs() as $run)
                            @php
                                $ranAt = $run->started_at ?? $run->created_at;
                            @endphp

                            <li class="border-t border-zinc-200 pt-2 first:border-0 first:pt-0 dark:border-white/10">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <span class="truncate text-sm font-medium">
                                        {{ $run->file_name ?? __('unnamed file') }}
                                    </span>

                                    <div class="flex items-center gap-2">
                                        @if ($ranAt !== null)
                                            <time
                                                class="text-xs text-zinc-500 dark:text-zinc-400"
                                                datetime="{{ $ranAt->toIso8601String() }}"
                                            >
                                                {{ $ranAt->isoFormat('LL, HH:mm') }}
                                            </time>
                                        @endif

                                        <flux:badge size="sm" :color="$this->badgeColour($run)">
                                            {{ $this->stateLabel($run) }}
                                        </flux:badge>

                                        <button
                                            type="button"
                                            class="text-sm font-medium text-vermilion-600 hover:text-vermilion-500 dark:text-vermilion-400 dark:hover:text-vermilion-300"
                                            wire:click="openRunModal({{ $run->id }})"
                                        >
                                            {{ __('Show details') }}
                                        </button>
                                    </div>
                                </div>

                                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                                    {{ $this->summary($run) }}
                                </p>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>

            {{--
                One modal per run, opened from the list or by the button that starts a run.

                It opens before the run row exists, so the first thing a reader sees is
                "Queued" and the checkpoints its action will pass. It polls until a worker
                creates the row, then follows it to the verdict. The list on the page stays
                still.

                The run floor is what makes the queued state watchable: the worker creates the
                row after this page has rendered, and history may already hold the previous
                finished run. `modalRun()` only returns a run newer than the floor.
            --}}
            <div x-on:open-import-run.window="$dispatch('modal-show', { name: 'import-run' })">
                <flux:modal
                    name="import-run"
                    class="max-w-lg"
                    :dismissible="! $this->modalRunIsRunning()"
                    :escapable="! $this->modalRunIsRunning()"
                    @close="closeRunModal"
                >
                    @php
                        $run = $this->modalRun();
                        $isQueued = $run === null && $this->modalOpen;

                        $phaseOrder = ['reading', 'extensions', 'series', 'categories'];
                        $phaseTitles = [
                            'reading' => __('Reading the file'),
                            'extensions' => __('Installing what it needs'),
                            'series' => __('Bringing your series across'),
                            'categories' => __('Filing your shelves'),
                        ];

                        $isInspection = $run !== null && $this->wasInspection($run);
                        $isSurveyQueued = $isQueued && ! $this->inspectOnly && $this->installExtensions;
                        $isReview = $run !== null && $run->isAwaitingConfirmation();
                        $isClosedReview = $run !== null && in_array($run->state, [ImportRun::DECLINED, ImportRun::EXPIRED], true);
                        $review = $isReview ? ($run->review ?? []) : [];

                        if ($run === null) {
                            $isAbandoned = false;
                            $isFinished = false;
                            $isRunning = false;
                            $statuses = array_fill_keys($phaseOrder, 'pending');
                        } else {
                            $note = (string) ($run->progress_note ?? '');
                            $isAbandoned = $this->abandoned($run);
                            $isFinished = in_array($run->state, [ImportRun::COMPLETE, ImportRun::FAILED, ImportRun::REFUSED, ImportRun::DECLINED, ImportRun::EXPIRED], true) || $isAbandoned;
                            $isRunning = $run->state === ImportRun::RUNNING && ! $isAbandoned;

                            if ($run->library_series === null) {
                                $phaseKey = 'reading';
                            } elseif (str_starts_with(trim($note), 'extensions:')) {
                                $phaseKey = 'extensions';
                            } elseif (preg_match('/^\s*\d+\s+of\s+\d+\s+series/i', $note)) {
                                $phaseKey = 'series';
                            } elseif (str_starts_with(trim($note), 'categories:')) {
                                $phaseKey = 'categories';
                            } else {
                                $phaseKey = 'finished';
                            }

                            $phaseIndex = array_search($phaseKey, $phaseOrder, true);
                            if ($phaseIndex === false) {
                                $phaseIndex = 4;
                            }

                            $statuses = [];

                            if ($isInspection || $isClosedReview) {
                                /*
                                 * An inspection reads the file and stops. Measured on the real
                                 * 41MB backup: the modal ticked "Installing what it needs",
                                 * "Bringing your series across" and "Filing your shelves",
                                 * none of which an inspect performs.
                                 *
                                 * A discarded or expired review has the same shape: the file
                                 * was read and answered without an import, so the other three
                                 * phases never ran and must not read as done.
                                 */
                                $statuses = ['reading' => 'done'];
                            } else {
                                foreach ($phaseOrder as $index => $key) {
                                    if ($isFinished) {
                                        if ($isAbandoned || in_array($run->state, [ImportRun::FAILED, ImportRun::REFUSED], true)) {
                                            $statuses[$key] = $index < $phaseIndex ? 'done' : ($index === $phaseIndex ? 'failed' : 'pending');
                                        } else {
                                            $statuses[$key] = 'done';
                                        }
                                    } elseif ($isRunning) {
                                        $statuses[$key] = $index < $phaseIndex ? 'done' : ($index === $phaseIndex ? 'running' : 'pending');
                                    } else {
                                        $statuses[$key] = 'pending';
                                    }
                                }
                            }
                        }

                        /*
                         * Only the checkpoints the chosen action will actually pass. A queued
                         * run has no row yet, so its mode comes from the page; a finished one
                         * is recognised from its counters.
                         */
                        $visiblePhases = ($isQueued ? ($this->inspectOnly || $this->installExtensions) : ($isInspection || $isClosedReview))
                            ? ['reading']
                            : $phaseOrder;
                        $stages = array_map(static fn (string $key): array => [
                            'key' => $key,
                            'status' => $statuses[$key] ?? 'pending',
                            'title' => $phaseTitles[$key],
                        ], $visiblePhases);
                    @endphp

                    @if ($isQueued || $run !== null)
                        <div @if ($this->shouldPoll()) wire:poll.3s.visible @endif>
                            @if ($isQueued)
                                <div class="flex items-center gap-2">
                                    <span class="size-2 rounded-full bg-zinc-400" aria-hidden="true"></span>

                                    <flux:heading size="lg">{{ __('Queued') }}</flux:heading>
                                </div>

                                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                                    {{ $this->startedFileName ?? __('the file you chose') }}
                                </p>

                                <p class="mt-4 text-sm" aria-live="polite">
                                    {{ $isSurveyQueued
                                        ? __('The file will be read in a moment, then you will see what it needs before anything installs.')
                                        : __('The file will be read in a moment.') }}
                                </p>

                                @if ($this->queueStalled())
                                    <flux:callout variant="danger" icon="exclamation-triangle" class="mt-4">
                                        {{ __('It is waiting in the queue because no worker has picked it up yet.') }}

                                        <code class="mt-2 block font-mono text-sm">php artisan queue:work</code>
                                    </flux:callout>
                                @endif
                            @else
                                <div class="flex items-center gap-2">
                                    <span
                                        class="size-2 rounded-full {{ match (true) {
                                            $isAbandoned => 'bg-red-500',
                                            $run->state === ImportRun::COMPLETE => 'bg-green-500',
                                            $run->state === ImportRun::RUNNING => 'animate-pulse bg-zinc-400',
                                            $run->state === ImportRun::FAILED => 'bg-red-500',
                                            $run->state === ImportRun::REFUSED => 'bg-amber-500',
                                            $run->state === ImportRun::AWAITING_CONFIRMATION => 'bg-amber-500',
                                            $run->state === ImportRun::EXPIRED => 'bg-amber-500',
                                            default => 'bg-zinc-400',
                                        } }}"
                                        aria-hidden="true"
                                    ></span>

                                    <flux:heading size="lg">
                                        {{ $this->stateLabel($run) }}
                                    </flux:heading>
                                </div>

                                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                                    {{ $run->file_name ?? __('unnamed file') }}
                                    @if ($run->format !== null || $run->schema_version !== null)
                                        , {{ $run->format ?? __('unknown') }} {{ __('format') }}
                                        @if ($run->schema_version !== null)
                                            {{ __('version') }} {{ $run->schema_version }}
                                        @endif
                                    @endif
                                </p>

                                @if (! $isReview && ! $this->wasInspection($run) && $run->library_series !== null)
                                    @php
                                        $pct = $this->percent($run) ?? 0;
                                    @endphp

                                    <div
                                        class="mt-4 h-1.5 w-full overflow-hidden rounded-full bg-zinc-200 dark:bg-zinc-700"
                                        role="progressbar"
                                        aria-valuemin="0"
                                        aria-valuemax="100"
                                        aria-valuenow="{{ $pct }}"
                                        aria-label="{{ __('Import progress') }}"
                                    >
                                        <div
                                            class="h-full rounded-full bg-zinc-900 transition-all duration-300 dark:bg-zinc-100"
                                            style="width: {{ $pct }}%"
                                        ></div>
                                    </div>

                                    <div class="mt-1 flex justify-between text-xs text-zinc-400">
                                        <span>{{ Number::format($run->series_processed ?? 0) }} {{ __('of') }} {{ Number::format($run->library_series) }} {{ __('series') }}</span>
                                        <span>{{ $this->elapsed($run) }}@if ($isRunning) {{ __('so far') }}@endif</span>
                                    </div>
                                @endif
                            @endif

                            @if ($isReview)
                                @php
                                    $stores = $review['stores'] ?? [];
                                    $unresolved = $review['unresolved'] ?? [];
                                    $already = (int) ($review['already'] ?? 0);
                                    $obsolete = (int) ($review['obsolete'] ?? 0);
                                    $missingSources = (int) ($review['missing_sources'] ?? 0);
                                @endphp

                                <div class="mt-4 space-y-2 text-sm">
                                    <p>
                                        {{ trans_choice(
                                            '{1}:count source in this backup needs an extension this server does not have.|[2,*]:count sources in this backup need an extension this server does not have.',
                                            $missingSources,
                                            ['count' => Number::format($missingSources)],
                                        ) }}
                                    </p>

                                    <p class="text-zinc-600 dark:text-zinc-300">
                                        {{ __('Nothing is installed yet. Tick the stores you trust, then press Import. Unticked stores are held back, and their series are filed by title so you can fill them in later.') }}
                                    </p>

                                    @if ($already > 0)
                                        <p class="text-xs text-zinc-500 dark:text-zinc-400">
                                            {{ __(':count sources already have an extension here and need nothing.', ['count' => Number::format($already)]) }}
                                        </p>
                                    @endif

                                    @if ($obsolete > 0)
                                        <p class="text-xs text-zinc-500 dark:text-zinc-400">
                                            {{ __(':count series sit on sources the backup itself marks gone. No store can bring those back.', ['count' => Number::format($obsolete)]) }}
                                        </p>
                                    @endif
                                </div>

                                @if (($review['catalogue_error'] ?? null) !== null)
                                    <flux:callout variant="danger" icon="exclamation-triangle" class="mt-4">
                                        {{ __('The extension catalogue could not be read, so this review cannot offer a store to trust. You can still import without extensions.') }}
                                    </flux:callout>
                                @endif

                                <div class="mt-4 space-y-3">
                                    @forelse ($stores as $store)
                                        <div class="rounded-lg border border-zinc-200 p-3 dark:border-white/10">
                                            <label class="flex items-start gap-3">
                                                <input
                                                    type="checkbox"
                                                    value="{{ $store['id'] }}"
                                                    wire:model="selectedStoreIds"
                                                    class="mt-0.5 size-4 rounded border-zinc-300 text-vermilion-600 focus:ring-vermilion-500 dark:border-zinc-600 dark:bg-zinc-900"
                                                />

                                                <span class="min-w-0">
                                                    <span class="block text-sm font-medium">{{ $store['name'] }}</span>
                                                    <span class="block break-all text-xs text-zinc-500 dark:text-zinc-400">{{ $store['index_url'] }}</span>
                                                </span>
                                            </label>

                                            <p class="mt-3 text-xs font-medium text-zinc-500 dark:text-zinc-400">{{ __('Signing key') }}</p>
                                            <code class="mt-1 block break-all font-mono text-xs">{{ $store['signing_key'] ?? __('This store publishes no signing key.') }}</code>

                                            <ul class="mt-3 space-y-1">
                                                @foreach ($store['packages'] as $package)
                                                    <li class="flex items-start justify-between gap-3 text-xs">
                                                        <span class="min-w-0">
                                                            <span class="font-medium">{{ $package['name'] ?? $package['pkg_name'] }}</span>
                                                            <span class="block break-all text-zinc-500 dark:text-zinc-400">
                                                                {{ $package['pkg_name'] }}@if (($package['version'] ?? null) !== null) {{ __('version') }} {{ $package['version'] }}@endif
                                                            </span>
                                                        </span>
                                                        <span class="flex-none text-zinc-500 dark:text-zinc-400">
                                                            {{ trans_choice('{1}:count series|[2,*]:count series', (int) $package['series'], ['count' => Number::format((int) $package['series'])]) }}
                                                        </span>
                                                    </li>
                                                @endforeach
                                            </ul>
                                        </div>
                                    @empty
                                        <p class="text-sm text-zinc-500 dark:text-zinc-400">
                                            {{ __('No store this server knows offers the extensions this backup needs.') }}
                                        </p>
                                    @endforelse
                                </div>

                                @if ($unresolved !== [])
                                    <div class="mt-4 rounded-lg border border-amber-300 p-3 dark:border-amber-500/40">
                                        <p class="text-sm font-medium">
                                            {{ trans_choice(
                                                '{1}:count package is in no store this server knows.|[2,*]:count packages are in no store this server knows.',
                                                count($unresolved),
                                                ['count' => Number::format(count($unresolved))],
                                            ) }}
                                        </p>

                                        <p class="mt-1 text-xs text-zinc-600 dark:text-zinc-300">
                                            {{ __('These cannot be installed from here. Their series will be filed by title and filled in if a store offers them later.') }}
                                        </p>

                                        <ul class="mt-2 space-y-1">
                                            @foreach ($unresolved as $package)
                                                <li class="flex items-start justify-between gap-3 text-xs">
                                                    <span class="min-w-0">
                                                        <span class="font-medium">{{ $package['name'] ?? $package['pkg_name'] }}</span>
                                                        <span class="block break-all text-zinc-500 dark:text-zinc-400">{{ $package['pkg_name'] }}</span>
                                                    </span>
                                                    <span class="flex-none text-zinc-500 dark:text-zinc-400">
                                                        {{ trans_choice('{1}:count series|[2,*]:count series', (int) $package['series'], ['count' => Number::format((int) $package['series'])]) }}
                                                    </span>
                                                </li>
                                            @endforeach
                                        </ul>
                                    </div>
                                @endif

                                <p class="mt-4 text-xs text-zinc-500 dark:text-zinc-400">
                                    {{ __('Ticking a store records your trust even if the import fails later. You can revoke it on the sources page. This review and any stored upload are removed after 24 hours if you do not choose.') }}
                                </p>

                                <div class="mt-6 flex flex-wrap items-center justify-end gap-2">
                                    <button
                                        type="button"
                                        class="mr-auto text-sm font-medium text-vermilion-600 hover:text-vermilion-500 dark:text-vermilion-400 dark:hover:text-vermilion-300"
                                        wire:click="discardReview"
                                    >
                                        {{ __('Discard') }}
                                    </button>

                                    <flux:button variant="filled" wire:click="importWithoutExtensions">
                                        {{ __('Import without extensions') }}
                                    </flux:button>

                                    <flux:button variant="primary" wire:click="confirmImport">
                                        {{ __('Import') }}
                                    </flux:button>
                                </div>
                            @endif

                            @if (! $isReview)
                            <x-stage-list :stages="$stages" />

                            @if ($run !== null)
                                <p
                                    class="mt-4 text-sm"
                                    aria-live="polite"
                                >
                                    {{ $this->summary($run) }}
                                </p>

                                <div class="mt-6 flex justify-end gap-2">
                                    @if ($isFinished)
                                        @if (in_array($run->state, [ImportRun::COMPLETE, ImportRun::DECLINED, ImportRun::EXPIRED], true))
                                            <flux:modal.close>
                                                <flux:button variant="primary">{{ __('Done') }}</flux:button>
                                            </flux:modal.close>
                                        @elseif ($run->state === ImportRun::REFUSED)
                                            <flux:modal.close>
                                                <flux:button variant="primary">{{ __('Try again') }}</flux:button>
                                            </flux:modal.close>
                                        @else
                                            <flux:modal.close>
                                                <flux:button variant="primary">{{ __('Show details') }}</flux:button>
                                            </flux:modal.close>
                                        @endif
                                    @else
                                        <flux:modal.close>
                                            <flux:button variant="filled" :disabled="true">{{ __('Close') }}</flux:button>
                                        </flux:modal.close>
                                    @endif
                                </div>
                            @else
                                <div class="mt-6 flex justify-end">
                                    <flux:modal.close>
                                        <flux:button variant="filled">{{ __('Close') }}</flux:button>
                                    </flux:modal.close>
                                </div>
                            @endif
                            @endif
                        </div>
                    @endif
                </flux:modal>
            </div>
        </div>
    </x-pages::settings.layout>
</section>
