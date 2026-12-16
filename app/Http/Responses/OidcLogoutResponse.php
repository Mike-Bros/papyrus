<?php

namespace App\Http\Responses;

use App\Oidc\Provider;
use App\Oidc\Settings;
use Illuminate\Http\JsonResponse;
use Laravel\Fortify\Contracts\LogoutResponse;
use Laravel\Fortify\Fortify;

/**
 * Fortify's logout response, plus RP-initiated logout for a session that began with SSO.
 *
 * Without the provider logout, `OIDC_AUTO_REDIRECT` signs the reader straight back in: the login
 * page sends them to the provider, the provider still has a session, and they are back in the
 * library a second after pressing Log out. So when the session was an SSO one and the provider
 * publishes an `end_session_endpoint`, the browser is sent there with the ID token as the hint.
 *
 * The ID token is read from the request rather than the session, because Fortify invalidates the
 * session before it asks for this response. The `Logout` listener in FortifyServiceProvider copies
 * it onto the request while the session still holds it.
 */
final class OidcLogoutResponse implements LogoutResponse
{
    public const ATTRIBUTE = 'papyrus.oidc_logout_id_token';

    public function toResponse($request)
    {
        if ($request->wantsJson()) {
            return new JsonResponse('', 204);
        }

        $idToken = $request->attributes->get(self::ATTRIBUTE);
        $settings = app(Settings::class);

        if (is_string($idToken) && $idToken !== '' && $settings->enabled() && $settings->providerLogout()) {
            $url = app(Provider::class)->endSessionUrl($idToken, route('login'));

            if ($url !== null) {
                return redirect()->away($url);
            }
        }

        return redirect(Fortify::redirects('logout', '/'));
    }
}
