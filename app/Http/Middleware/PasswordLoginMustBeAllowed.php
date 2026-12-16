<?php

namespace App\Http\Middleware;

use App\Oidc\Settings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Closes the password endpoints when `OIDC_PASSWORD_LOGIN=false`.
 *
 * Hiding the form is not enough, because Fortify's routes would still take a POST. The sign-up
 * form and the password reset routes go too, since each of them ends in a password nobody could
 * use. Passkeys stay: they are a separate credential the account holder registered.
 *
 * Appended to the web stack for the same reason `RegistrationMustBeAllowed` is: Fortify registers
 * these routes itself, so a route middleware cannot be attached to them from routes/web.php.
 *
 * `Settings::passwordLoginAllowed()` is true whenever SSO is not fully configured, so this cannot
 * close the only way in. The recovery path for an operator whose provider is down is to set
 * `OIDC_PASSWORD_LOGIN=true` and restart, or to run `php artisan users:create`.
 */
class PasswordLoginMustBeAllowed
{
    private const PASSWORD_ROUTES = [
        'login.store',
        'register',
        'register.store',
        'password.request',
        'password.email',
        'password.reset',
        'password.update',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs(...self::PASSWORD_ROUTES) && ! app(Settings::class)->passwordLoginAllowed()) {
            abort(404);
        }

        return $next($request);
    }
}
