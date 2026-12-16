<?php

namespace App\Oidc;

/**
 * What `config('papyrus.oidc')` means, answered in one place.
 *
 * The login page, the routes, the password-login gate and the logout response all ask whether
 * single sign-on is on. Reading the config in each of them would give four answers to one question,
 * and the case where they disagree is the dangerous one: a page that hides the password form while
 * the SSO button is missing because the issuer was left empty. So `enabled()` requires the issuer,
 * the client id and the secret, and `passwordLoginAllowed()` is true whenever `enabled()` is false.
 */
final class Settings
{
    public function enabled(): bool
    {
        return (bool) config('papyrus.oidc.enabled')
            && $this->issuer() !== ''
            && $this->clientId() !== ''
            && $this->clientSecret() !== '';
    }

    public function issuer(): string
    {
        return trim((string) config('papyrus.oidc.issuer'));
    }

    public function clientId(): string
    {
        return trim((string) config('papyrus.oidc.client_id'));
    }

    public function clientSecret(): string
    {
        return (string) config('papyrus.oidc.client_secret');
    }

    /**
     * The requested scopes, with `openid` added when the setting left it out, because without it
     * the provider is speaking plain OAuth and returns no ID token.
     */
    public function scopes(): string
    {
        $scopes = preg_split('/\s+/', trim((string) config('papyrus.oidc.scopes')), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (! in_array('openid', $scopes, true)) {
            array_unshift($scopes, 'openid');
        }

        return implode(' ', array_unique($scopes));
    }

    public function redirectUri(): string
    {
        $configured = trim((string) config('papyrus.oidc.redirect_uri'));

        return $configured !== '' ? $configured : route('oidc.callback');
    }

    public function buttonLabel(): string
    {
        $configured = trim((string) config('papyrus.oidc.button_label'));

        return $configured !== '' ? $configured : __('Sign in with SSO');
    }

    public function autoRedirect(): bool
    {
        return $this->enabled() && (bool) config('papyrus.oidc.auto_redirect');
    }

    public function allowsRegistration(): bool
    {
        return (bool) config('papyrus.oidc.allow_registration');
    }

    public function adminGroup(): string
    {
        return trim((string) config('papyrus.oidc.admin_group'));
    }

    public function groupsClaim(): string
    {
        $claim = trim((string) config('papyrus.oidc.groups_claim'));

        return $claim !== '' ? $claim : 'groups';
    }

    /**
     * Password login can only be turned off while SSO is actually usable. A typo in the issuer
     * must not leave an install with no way in at all.
     */
    public function passwordLoginAllowed(): bool
    {
        return ! $this->enabled() || (bool) config('papyrus.oidc.password_login', true);
    }

    public function providerLogout(): bool
    {
        return (bool) config('papyrus.oidc.provider_logout', true);
    }

    public function leeway(): int
    {
        return max(0, (int) config('papyrus.oidc.leeway', 60));
    }

    public function timeout(): int
    {
        return max(1, (int) config('papyrus.oidc.timeout', 10));
    }

    public function cacheSeconds(): int
    {
        return max(0, (int) config('papyrus.oidc.cache_seconds', 3600));
    }
}
