<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Http\Controllers\OidcController;
use App\Http\Responses\FailedPasswordResetLinkRequestResponse;
use App\Http\Responses\OidcLogoutResponse;
use App\Oidc\Settings as OidcSettings;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse as FailedPasswordResetLinkRequestResponseContract;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        /*
         * A failed reset request answers like a successful one, so an unknown address cannot be
         * told apart from a registered one. Fortify's stock response is a 422 with the broker's
         * "we cannot find a user" message, which is the enumeration oracle SEC-01 closes.
         */
        $this->app->singleton(
            FailedPasswordResetLinkRequestResponseContract::class,
            FailedPasswordResetLinkRequestResponse::class,
        );

        $this->app->singleton(LogoutResponseContract::class, OidcLogoutResponse::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
        $this->keepIdTokenForLogout();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(CreateNewUser::class);
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        /*
         * With OIDC_AUTO_REDIRECT the login page is the provider's. Some cases still show this
         * page: a failed SSO attempt (going back to the provider would loop), a failed password
         * attempt, a status message such as a completed password reset, and `?local`, which is
         * how a reader with a password account reaches the form.
         */
        Fortify::loginView(function (Request $request) {
            if (app(OidcSettings::class)->autoRedirect()
                && ! $request->has('local')
                && ! $request->session()->has('oidc_error')
                && ! $request->session()->has('errors')
                && ! $request->session()->has('status')) {
                return redirect()->route('oidc.redirect');
            }

            return view('pages::auth.login');
        });
        Fortify::verifyEmailView(fn () => view('pages::auth.verify-email'));
        Fortify::twoFactorChallengeView(fn () => view('pages::auth.two-factor-challenge'));
        Fortify::confirmPasswordView(fn () => view('pages::auth.confirm-password'));
        Fortify::registerView(fn () => view('pages::auth.register'));
        Fortify::resetPasswordView(fn () => view('pages::auth.reset-password'));
        Fortify::requestPasswordResetLinkView(fn () => view('pages::auth.forgot-password'));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('passkeys', function (Request $request) {
            $credentialId = $request->input('credential.id');

            return Limit::perMinute(10)->by(
                ($credentialId ?: $request->session()->getId()).'|'.$request->ip(),
            );
        });
    }

    /**
     * Copy the ID token out of the session before Fortify invalidates it, so the logout response
     * can still hand it to the provider. See OidcLogoutResponse.
     */
    private function keepIdTokenForLogout(): void
    {
        Event::listen(Logout::class, function (): void {
            if (! app()->bound('session') || ! session()->isStarted()) {
                return;
            }

            $idToken = session()->get(OidcController::SESSION_ID_TOKEN);

            if (is_string($idToken) && app()->bound('request')) {
                request()->attributes->set(OidcLogoutResponse::ATTRIBUTE, $idToken);
            }
        });
    }
}
