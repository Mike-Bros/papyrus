<?php

namespace App\Providers;

use App\Backup\BackupLibrary;
use App\Import\BackupReaders;
use App\Import\Tachibk\TachibkReader;
use App\Import\Tachimanga\TachimangaReader;
use App\Livewire\Onboarding\FirstRunTour;
use App\Models\User;
use App\Search\Deduplicator;
use App\Search\TitleNormalizer;
use App\Support\Deployment;
use App\Support\Library;
use App\Support\LocalePreference;
use App\Support\LocalReaderAccount;
use App\Support\Registration;
use App\Support\Suwayomi\Timestamps;
use App\Support\Translation\GuardedTranslationLoader;
use App\Support\UploadLimit;
use App\Suwayomi\AuthManager;
use App\Suwayomi\Gateway;
use App\Suwayomi\StoreHostResolver;
use App\Suwayomi\SystemStoreHostResolver;
use App\Suwayomi\Transport;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\Registered;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Translation\Loader;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Livewire\Livewire;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        /*
         * Translation keys are copy, not file paths.
         *
         * The framework reads a key that is not in a JSON file as a group name, so an English
         * sentence became `lang/en/Forgot your password?.php`. The packaged ini's open_basedir
         * made that lookup warn, Laravel made the warning a ViewException, and the login page
         * answered 500. The guard refuses a locale, group or namespace that is not a path-safe
         * translation segment before the loader asks the filesystem.
         *
         * Extending rather than rebinding keeps the framework's FileLoader, its vendor language
         * path and its namespace hints. The translator is resolved lazily, so this extender is in
         * place before the first translation reaches the loader; a test asks the resolved
         * translator for its loader so a provider ordering change cannot silently skip it.
         */
        $this->app->extend(
            'translation.loader',
            static fn (Loader $loader): GuardedTranslationLoader => new GuardedTranslationLoader($loader),
        );

        /*
         * Scoped, not singleton, so it is shared within one request and fresh for the next,
         * which is what a class carrying request state wants.
         *
         * Auto resolution handed out a new instance per `app()` call, so the failure the
         * fetch recorded was invisible to whoever asked about it afterwards. Measured on the
         * library page: the fetch knew why it returned nothing and the view could not see it.
         */
        $this->app->scoped(Library::class);

        /*
         * The backups folder, resolved once per request.
         *
         * Bound rather than constructed at the call site, because a page that news up the folder itself
         * cannot be tested: the test would point at the checkout's own directory, which nothing writes
         * to, and every assertion on the page would be vacuously true against an empty folder.
         *
         * This is the same mistake the `Library` binding above exists to fix, and it is worth naming:
         * the object knows where things are, so the temptation is for the caller to ask it directly,
         * which puts the knowledge back in two places.
         */
        $this->app->scoped(BackupLibrary::class, static fn (): BackupLibrary => BackupLibrary::forThisInstall());

        $this->app->singleton(Timestamps::class);
        $this->app->singleton(Transport::class);
        $this->app->singleton(AuthManager::class);
        $this->app->singleton(Gateway::class);
        $this->app->singleton(StoreHostResolver::class, SystemStoreHostResolver::class);
        $this->app->singleton(Deployment::class);
        $this->app->singleton(TitleNormalizer::class);

        /*
         * The first-account claim, shared within one request.
         *
         * `Registration` now carries request state: the claim lock taken by the registration
         * middleware and released after the account is written. The middleware and Fortify's
         * sign-up action reach it through two different `app()` calls in the same request, so a
         * fresh instance per call would release nothing and hold the claim nowhere. Scoped is the
         * same shape `Library` uses above for the same reason, and it is fresh for the next
         * request rather than leaked across them.
         */
        $this->app->scoped(Registration::class);

        /*
         * The cache lock provider, bound to the resolved store.
         *
         * ## Why it cannot simply be `cache`
         *
         * Because `CacheManager` implements the `Factory` contract and not `LockProvider`. Its
         * `lock()` works anyway, through `__call` forwarding to the driver, which is the dangerous
         * shape: the call succeeds at runtime and the type system says nothing is there. Depending on
         * it would work in every test and in production, and would mean this container entry was a
         * claim rather than a fact.
         *
         * So it resolves the driver behind the repository and checks it, because "the store can take
         * locks" is the only property `Registration` actually depends on. A cache driver configured
         * to something that cannot lock fails here with a sentence saying so, rather than producing
         * an install where two simultaneous sign-ups are both allowed through.
         */
        $this->app->bind(LockProvider::class, function ($app): LockProvider {
            $store = $app->make('cache')->driver()->getStore();

            if (! $store instanceof LockProvider) {
                throw new RuntimeException(sprintf(
                    'The cache store [%s] cannot take locks, so first-run registration cannot be '
                        .'made safe. Configure a store that implements %s.',
                    $store::class,
                    LockProvider::class,
                ));
            }

            return $store;
        });

        /*
         * The one place the supported backup formats are listed.
         *
         * Both the inspect command and the importer take a list of readers, so a second
         * format has to be registered here once rather than remembered in two places. The
         * order is the order they are asked in, and `recognises()` sniffs magic bytes, so a
         * file two readers both claim goes to the first. Nothing claims two files today.
         */
        $this->app->singleton(BackupReaders::class, fn ($app): BackupReaders => new BackupReaders([
            $app->make(TachimangaReader::class),
            $app->make(TachibkReader::class),
        ]));

        // The fuzzy-merge threshold is a primitive, so the container cannot
        // infer it. Binding it here keeps the value in config, where it can be
        // tuned against the measured similarities documented there.
        $this->app->singleton(Deduplicator::class, fn ($app): Deduplicator => new Deduplicator(
            $app->make(TitleNormalizer::class),
            (float) config('papyrus.search.dedupe_fuzzy_threshold', 0.95),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->forceConfiguredRootUrl();
        $this->configureTrustedProxies();
        $this->allowTemporaryUploadsToTheServerCeiling();
        $this->rememberTheLocalReader();
        $this->rememberGuestLocaleOnAuthentication();
        $this->forgetGuestLocaleOnLogout();
        $this->defineInstallOwnerGate();

        Livewire::component('onboarding.first-run-tour', FirstRunTour::class);
    }

    /**
     * Build absolute URLs from the configured origin, never from the request.
     *
     * ## Why the request is the wrong source
     *
     * Laravel's URL generator takes its root from the incoming request, including the Host
     * header. The password reset notification builds its link with `url(route(...))`, so a
     * request carrying `Host: evil.example` produced a reset link pointing at that host. The
     * token in the link is then handed to whoever controls it when the reader clicks.
     *
     * Forcing the root from `APP_URL` fixes every absolute URL at once, including the reset
     * link and the cached showcase payload, rather than patching one notification. The scheme
     * is forced only for an HTTPS origin, because forcing it unconditionally would send a
     * plain development checkout to a scheme it does not serve.
     *
     * Guarded on a non-empty string rather than assumed: `APP_URL` is optional, and a caller
     * who removed it should get the old request-derived root rather than a URL that starts
     * with an empty string.
     */
    private function forceConfiguredRootUrl(): void
    {
        $url = config('app.url');

        if (! is_string($url) || $url === '') {
            return;
        }

        URL::forceRootUrl($url);

        if (str_starts_with($url, 'https://')) {
            URL::forceScheme('https');
        }
    }

    /**
     * Trust forwarded proxy headers only when `TRUSTED_PROXIES` is configured.
     *
     * Read through `config()` rather than `env()` directly so the setting still applies after
     * `php artisan config:cache`. When empty, `TrustProxies::at()` is left untouched so desktop
     * loopback installs keep ignoring forwarded headers.
     */
    private function configureTrustedProxies(): void
    {
        $configured = trim((string) config('papyrus.trusted_proxies', ''));

        if ($configured === '') {
            return;
        }

        TrustProxies::at(
            $configured === '*'
                ? '*'
                : array_values(array_filter(array_map('trim', explode(',', $configured)))),
        );
    }

    /**
     * Let Livewire receive a file as large as PHP itself will take.
     *
     * ## Why the framework default is the wrong ceiling here
     *
     * Livewire validates every temporary upload against `max:12288` kilobytes unless the
     * application names rules, and that is 12MB. A measured real backup is 41MB, so a
     * file the import page would accept was refused by the upload endpoint before the
     * page's own check ever saw it. The page reports the server's ceiling and the
     * endpoint that receives the file has to enforce the same number, or the two
     * disagree in the one place a reader can reach.
     *
     * ## Why an unlimited server drops the rule rather than capping at zero
     *
     * `post_max_size = 0` or `upload_max_filesize = 0` means no limit, which
     * {@see UploadLimit::bytes()} reports as zero. A `max:0` rule would read as "nothing
     * may be uploaded", the opposite. Without a max rule PHP's own ini still decides
     * what arrives, which is what "no limit" was asking for.
     */
    private function allowTemporaryUploadsToTheServerCeiling(): void
    {
        $ceiling = UploadLimit::bytes();
        $rules = ['required', 'file'];

        if ($ceiling > 0) {
            $rules[] = 'max:'.intdiv($ceiling, 1024);
        }

        config(['livewire.temporary_file_upload.rules' => $rules]);
    }

    /**
     * Record the first account as this install's local reader.
     *
     * ## Why this hangs off the event rather than off the sign-up action
     *
     * Because the action is the wrong seam. `CreateNewUser` is also used by the console command and
     * by anything else that makes an account, and the thing worth remembering is "this install now
     * has its reader", which is true whichever way the account arrived. Listening to the event means
     * a reader who signs themselves up in the browser gets the same treatment as one created by
     * `users:create`, without either path knowing the other exists.
     *
     * ## Why the handler writes the address and nothing else
     *
     * See `LocalReaderAccount`. The short version is that the password is hashed in the database, so
     * anything that could sign the reader in unattended would have to keep the plaintext on disk,
     * which is the leak `users:create` refuses on purpose.
     */
    private function rememberTheLocalReader(): void
    {
        Event::listen(Registered::class, function (Registered $event): void {
            /*
             * The event carries an `Authenticatable`, not a `User`, and the address is what is being
             * recorded. Anything that is not one of this app's user models has no address to record,
             * so it is passed over rather than assumed to.
             */
            if ($event->user instanceof User) {
                app(LocalReaderAccount::class)->remember($event->user->email);
            }
        });
    }

    /**
     * Define the abilities that belong to the install rather than to one reader.
     *
     * One definition rather than a role comparison at each call site, because the whole
     * point of the gate is that every screen asks the same question. `manage-install`
     * names the install-wide actions; it does not make the account an administrator of
     * anything outside this database.
     */
    private function defineInstallOwnerGate(): void
    {
        Gate::define('manage-install', fn (User $user): bool => $user->isInstallOwner());
    }

    /**
     * Keep a guest's language choice when the account has no usable preference.
     *
     * A reader who switches language before signing in has made a choice, but
     * the session is the only place it lives until an account exists. Login and
     * registration are the two moments it can become durable. An existing
     * catalogued preference always wins, and an uncatalogued session value is
     * ignored.
     */
    private function rememberGuestLocaleOnAuthentication(): void
    {
        $remember = function (User $user): void {
            if (! app()->bound('session') || ! session()->isStarted()) {
                return;
            }

            $locale = session('locale');

            app(LocalePreference::class)->adopt($user, is_string($locale) ? $locale : null);
        };

        Event::listen(Login::class, function (Login $event) use ($remember): void {
            if ($event->user instanceof User) {
                $remember($event->user);
            }
        });

        Event::listen(Registered::class, function (Registered $event) use ($remember): void {
            if ($event->user instanceof User) {
                $remember($event->user);
            }
        });
    }

    /**
     * Do not let one reader's guest language follow the next reader on a shared install.
     *
     * Fortify invalidates the session after this event, so the forget is belt and
     * braces. It also covers the Livewire logout action, which calls the guard
     * directly.
     */
    private function forgetGuestLocaleOnLogout(): void
    {
        Event::listen(Logout::class, function (): void {
            if (app()->bound('session') && session()->isStarted()) {
                session()->forget('locale');
            }
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        /*
         * The margins, stated once as data and consumed from that one place. `Password::defaults()`
         * builds the validating rule from them, and the register page's margin meter lists them from
         * them, so the browser can never know a different password law than the server enforces.
         *
         * One posture in every environment, because a meter that shows the reader what the app
         * enforced "depending on APP_ENV" gave the checkout a floor the installs do not have; the
         * meter has to show what the server asks, whatever environment it renders in.
         *
         * The breach check is the one margin a browser cannot run: it phones the compromise
         * database over the network, so it stays a server-only step. `breach_on_submit` carries
         * that fact to the meter, which renders it as a pending line rather than faking a tick,
         * and stays off here so neither the suite nor a dev machine owes the call.
         */
        config(['papyrus.password_margins' => [
            'min' => 12,
            'mixedCase' => true,
            'letters' => true,
            'numbers' => true,
            'symbols' => true,
            'breach_on_submit' => app()->isProduction(),
        ]]);

        Password::defaults(function (): Password {
            $rule = Password::min((int) config('papyrus.password_margins.min'))
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols();

            if ((bool) config('papyrus.password_margins.breach_on_submit')) {
                $rule->uncompromised();
            }

            return $rule;
        });
    }
}
