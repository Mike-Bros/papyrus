# Single sign-on with OpenID Connect

Papyrus can sign readers in through an OpenID Connect (OIDC) provider such as authentik,
Keycloak, Authelia or Pocket ID. It is off unless you turn it on. Password login, two-factor
authentication and passkeys keep working beside it unless you choose to hide password login.

This is meant for a server install behind HTTPS, such as the Docker stack in
[DOCKER.md](DOCKER.md). The packaged Windows install on loopback has no use for it.

## Settings

All of these go in `.env`. Restart the web container or run `php artisan config:clear` after
changing them.

| Setting | Default | Meaning |
| --- | --- | --- |
| `OIDC_ENABLED` | `false` | Turns SSO on. It stays off unless the issuer, client id and client secret are also set. |
| `OIDC_ISSUER` | | The issuer URL exactly as the provider publishes it, including any trailing slash. Papyrus reads `<issuer>/.well-known/openid-configuration`. |
| `OIDC_CLIENT_ID` | | The client id of the application you create at the provider. |
| `OIDC_CLIENT_SECRET` | | Its client secret. Treat it like `APP_KEY`. |
| `OIDC_SCOPES` | `openid email profile` | Scopes to request. `openid` is added if it is missing. Add `groups` if your provider puts the groups claim behind its own scope. |
| `OIDC_REDIRECT_URI` | `APP_URL/auth/oidc/callback` | Only when the outside-facing address differs from `APP_URL`. |
| `OIDC_BUTTON_LABEL` | `Sign in with SSO` | The text on the login button. The default is translated; a value you set is shown as written. |
| `OIDC_AUTO_REDIRECT` | `false` | Skip the login page and go straight to the provider. `/login?local` still shows the page. |
| `OIDC_ALLOW_REGISTRATION` | `false` | Create an account the first time somebody new signs in. Separate from the sign-up form. |
| `OIDC_ADMIN_GROUP` | | A group name. Members become the install owner role. Empty leaves roles alone. |
| `OIDC_GROUPS_CLAIM` | `groups` | The claim that holds the group names. A dotted path works, for example `realm_access.roles`. |
| `OIDC_PASSWORD_LOGIN` | `true` | Set `false` to hide and close password login. Ignored while SSO is not fully configured. |
| `OIDC_PROVIDER_LOGOUT` | `true` | On logout, also send the browser to the provider's `end_session_endpoint` when it has one. |
| `OIDC_TIMEOUT` | `10` | Seconds to wait for the provider on each request. |

At the provider, register `APP_URL/auth/oidc/callback` as the redirect URI. If the provider
asks for allowed post-logout redirect URIs, add `APP_URL/login`.

## How it works

Papyrus uses the authorization code flow with `state`, a `nonce` and PKCE (S256). The client
secret is sent to the token endpoint with HTTP Basic, or in the form body when the provider
only advertises `client_secret_post`.

The ID token is verified before any claim in it is used:

- the signature against the provider's published keys (JWKS). Only asymmetric algorithms
  are accepted: RS256, RS384, RS512, ES256, ES384 and EdDSA. A token signed with HS256 or
  with no signature is refused;
- `iss` must equal `OIDC_ISSUER`;
- `aud` must contain `OIDC_CLIENT_ID`, and when there are several audiences, `azp` must be
  the client id;
- `exp` must be present and in the future, with 60 seconds of allowed clock skew;
- `nonce` must match the one sent for this sign-in.

The discovery document and the keys are cached for an hour. A token signed with a key id that
is not in the cached set causes one fresh fetch of the keys, so a key rotation at the provider
does not need a restart.

Claims are read from the ID token only. The userinfo endpoint is not called. Make sure the
provider puts `email`, `email_verified` and, if you use `OIDC_ADMIN_GROUP`, the groups claim
in the ID token. authentik, Keycloak and Pocket ID do this by default for the scopes above.
Authelia needs a claims policy that lists them for the ID token.

When a check fails, the login page says that sign-in failed and the reason is written to the
application log as a warning beginning `OIDC sign-in failed:`.

## Which account a sign-in becomes

The provider's issuer and subject (`sub`) are stored on the account the first time it signs
in with SSO. After that:

1. **Issuer and subject.** An account already linked to this identity is used, whatever
   email address the provider now sends.
2. **Verified email.** Otherwise, an account with the same email address is linked, but only
   when the token says `email_verified` is true (the boolean, or the string `"true"`). The
   account keeps its library, settings and password. If the provider has not verified the
   address, the sign-in is refused and nothing is linked, because anybody able to set an
   unverified address at the provider could otherwise take over that account.
3. **New account.** Otherwise, with `OIDC_ALLOW_REGISTRATION=true`, a new account is made
   from the token's email address and name. The email address is required. The account is
   marked verified when the provider verified the address, or in `single` mode. Its password
   is random and is never shown; the reader can set one with the password reset link if they
   want password login too. Without `OIDC_ALLOW_REGISTRATION`, the sign-in is refused with a
   message to ask the install owner for an account.

In `single` mode a new account is only made while the install has no account at all, the same
rule the sign-up form follows. An account that is already linked to a different subject is
not relinked.

To move existing password accounts onto SSO, make sure each person's address at the provider
matches their Papyrus address and is verified there, then have them sign in with the SSO
button once.

## Roles

With `OIDC_ADMIN_GROUP` set, the role is decided again on every SSO sign-in:

- a member of the group becomes the install owner;
- a non-member who is an install owner is demoted to reader, **unless** they are the only
  install owner, so the install is never left without one;
- a token with no groups claim at all changes nothing. A missing claim usually means a missing
  scope or mapping, which says nothing about membership.

A new account made by SSO follows the same rule as the sign-up form for the first account: the
first account on an empty install becomes the install owner even when no admin group is set.
Roles are not changed by password or passkey logins.

## Two-factor authentication

An SSO sign-in does not ask for Papyrus's own two-factor code, even on an account that has
two-factor turned on. The provider has already authenticated the person, so enforce MFA at the
provider. Password logins on the same account still ask for the code.

## Hiding password login

`OIDC_PASSWORD_LOGIN=false` removes the email and password form from the login page and answers
404 for the password login, sign-up and password reset endpoints. Passkeys stay available.

It only takes effect while SSO is fully configured, so a missing issuer, client id or secret
brings the form back. If the provider is down or misconfigured, the recovery path is on the
server: set `OIDC_PASSWORD_LOGIN=true` (or `OIDC_ENABLED=false`) and restart, or create an
account with `php artisan users:create --admin`. None of these can be changed from a web page,
so nobody can lock themselves out through the browser.

## Logout

Logout always ends the Papyrus session. When the session began with SSO, the provider
publishes an `end_session_endpoint` and `OIDC_PROVIDER_LOGOUT` is on, the browser is then sent
there with the ID token as `id_token_hint` and `APP_URL/login` as `post_logout_redirect_uri`.

Without a provider logout, `OIDC_AUTO_REDIRECT` signs the reader straight back in, because the
login page sends them to a provider that still has a session.

SSO sign-ins set Laravel's remember cookie, so a reader stays signed in to Papyrus past
`SESSION_LIFETIME` until they log out.

## Example: authentik

1. In the admin interface, open **Applications > Providers** and create an
   **OAuth2/OpenID Provider**.
    - **Client type:** Confidential.
    - **Redirect URIs:** Strict, `https://manga.example.com/auth/oidc/callback`.
    - **Signing Key:** choose a certificate, for example the self-signed one authentik creates.
      Without a signing key authentik signs ID tokens with HS256, which Papyrus refuses.
    - **Scopes:** keep the default `openid`, `email` and `profile` mappings. authentik's
      `profile` mapping includes a `groups` claim with the user's group names.
2. Create an **Application** that uses this provider, with the slug `papyrus`.
3. Open the provider and copy the **OpenID Configuration Issuer**, the client id and the
   client secret.
4. Check the **Preview** tab of the provider for a user: the ID token should carry `email`,
   `email_verified: true` and `groups`. If `email_verified` is false, existing accounts will
   not be linked by email; add a scope mapping that returns the verified state you trust.
5. Set `.env`:

```dotenv
OIDC_ENABLED=true
OIDC_ISSUER=https://auth.example.com/application/o/papyrus/
OIDC_CLIENT_ID=<client id>
OIDC_CLIENT_SECRET=<client secret>
OIDC_BUTTON_LABEL="Sign in with authentik"
OIDC_ADMIN_GROUP="authentik Admins"
# Optional:
# OIDC_ALLOW_REGISTRATION=true
# OIDC_AUTO_REDIRECT=true
# OIDC_PASSWORD_LOGIN=false
```

The issuer ends with a slash in authentik, and it must be copied with the slash, because the
`iss` claim is compared exactly.

## What is not covered

- Linking or unlinking an SSO identity from the settings page. Linking happens at sign-in.
- The userinfo endpoint and front-channel or back-channel logout.
- Signing in an account that has no email address at the provider.
- A reader who only ever signed in with SSO has a random password, so pages that ask to
  confirm the password (two-factor and passkey settings) need a password set first through
  the reset link. That needs working mail and password login left on.
