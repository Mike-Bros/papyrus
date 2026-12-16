<?php

namespace App\Http\Controllers;

use App\Oidc\OidcException;
use App\Oidc\Provider;
use App\Oidc\Settings;
use App\Oidc\SignIn;
use App\Oidc\SignInRefused;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Sign-in with an OpenID Connect provider.
 *
 * Both routes answer 404 while SSO is off, so an install that never configured it exposes nothing
 * new. A failure goes back to the login page with one sentence and never to the provider again, so
 * `OIDC_AUTO_REDIRECT` cannot turn a broken provider into a redirect loop. The specific reason is
 * written to the log for the operator and kept off the page.
 *
 * ## Why SSO skips Papyrus's own two-factor challenge
 *
 * Fortify asks for a TOTP code inside its password login pipeline, which this controller does not
 * use. The provider has already authenticated the person, with whatever second factor it enforces,
 * and asking again here would be a second MFA prompt that only exists for people who once enabled
 * it on a password account. docs/SSO.md says so, so an operator knows MFA belongs at the provider.
 */
class OidcController extends Controller
{
    public const SESSION_FLOW = 'oidc.flow';

    public const SESSION_ID_TOKEN = 'oidc.id_token';

    public function redirect(Request $request, Settings $settings, Provider $provider): RedirectResponse
    {
        abort_unless($settings->enabled(), 404);

        $flow = [
            'state' => Str::random(40),
            'nonce' => Str::random(40),
            /*
             * RFC 7636 asks for 43 to 128 characters from the unreserved set. Str::random draws
             * from letters and digits only, which is a subset of that set.
             */
            'verifier' => Str::random(96),
        ];

        try {
            $url = $provider->authorizationUrl($flow['state'], $flow['nonce'], $flow['verifier']);
        } catch (OidcException $e) {
            return $this->failed($e);
        }

        $request->session()->put(self::SESSION_FLOW, $flow);

        return redirect()->away($url);
    }

    public function callback(Request $request, Settings $settings, Provider $provider, SignIn $signIn): RedirectResponse
    {
        abort_unless($settings->enabled(), 404);

        $flow = $request->session()->pull(self::SESSION_FLOW);
        $state = $request->query('state');

        if (! is_array($flow) || ! is_string($state) || ! is_string($flow['state'] ?? null) || ! hash_equals($flow['state'], $state)) {
            return $this->refused(__('The sign-in request expired before your identity provider answered. Start again.'));
        }

        $code = $request->query('code');

        if ($request->query('error') !== null || ! is_string($code) || $code === '') {
            return $this->refused(__('Your identity provider did not approve the sign-in.'));
        }

        try {
            $tokens = $provider->exchange($code, (string) $flow['verifier']);
            $claims = $provider->verify($tokens['id_token'], (string) $flow['nonce']);
        } catch (OidcException $e) {
            return $this->failed($e);
        }

        try {
            $user = $signIn->user($claims);
        } catch (SignInRefused $e) {
            return $this->refused($e->getMessage());
        }

        Auth::guard('web')->login($user, remember: true);
        $request->session()->regenerate();

        /*
         * Kept for RP-initiated logout, where the provider asks for the token it issued as the
         * hint. It is not a credential this application accepts for anything.
         */
        $request->session()->put(self::SESSION_ID_TOKEN, $tokens['id_token']);

        return redirect()->intended((string) config('fortify.home'));
    }

    private function failed(OidcException $e): RedirectResponse
    {
        Log::warning('OIDC sign-in failed: '.$e->getMessage());

        return $this->refused(__('Sign-in with your identity provider failed. Try again, or ask the install owner to check the server log.'));
    }

    private function refused(string $message): RedirectResponse
    {
        return redirect()->route('login')->with('oidc_error', $message);
    }
}
