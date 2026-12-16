<?php

namespace App\Oidc;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The conversation with one OpenID Connect provider: discovery, the authorization URL, the code
 * exchange, and verification of the ID token it returns.
 *
 * ## Why the HTTP is Laravel's and only the JWT is a library
 *
 * Discovery and the token exchange are three small requests, and making them with `Http` keeps
 * them under the application's own timeouts and lets a test answer them with `Http::fake()`. The
 * part worth not writing by hand is signature verification against a JWK set, which is what
 * `firebase/php-jwt` does. The claim checks that library does not do for OIDC (issuer, audience,
 * authorized party, nonce, a required `exp`) are done here, after the signature has passed.
 *
 * ## Why only asymmetric algorithms
 *
 * An ID token signed with HS256 is keyed with the client secret, and accepting it alongside RS256
 * is the shape of the algorithm-confusion attack where a public key is used as an HMAC secret.
 * Every provider this was written against signs with RS256 or ES256 by default, so the symmetric
 * family and `none` are refused outright.
 */
final class Provider
{
    /**
     * @var list<string>
     */
    public const ALGORITHMS = ['RS256', 'RS384', 'RS512', 'ES256', 'ES384', 'EdDSA'];

    public function __construct(private readonly Settings $settings) {}

    /**
     * The provider's discovery document, cached so a sign-in is not two extra round trips.
     *
     * @return array<string, mixed>
     *
     * @throws OidcException
     */
    public function discovery(): array
    {
        /** @var array<string, mixed> $document */
        $document = Cache::remember(
            $this->cacheKey('discovery'),
            $this->settings->cacheSeconds(),
            fn (): array => $this->fetchDiscovery(),
        );

        return $document;
    }

    /**
     * The URL that sends the browser to the provider.
     *
     * `state` ties the callback to this browser's session, `nonce` ties the ID token to this
     * request, and the PKCE challenge means a code intercepted on the way back cannot be
     * exchanged without the verifier, which never leaves the session.
     *
     * @throws OidcException
     */
    public function authorizationUrl(string $state, string $nonce, string $verifier): string
    {
        $endpoint = $this->endpoint('authorization_endpoint');

        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => $this->settings->clientId(),
            'redirect_uri' => $this->settings->redirectUri(),
            'scope' => $this->settings->scopes(),
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::challenge($verifier),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);

        return $endpoint.(str_contains($endpoint, '?') ? '&' : '?').$query;
    }

    /**
     * Trade the authorization code for tokens.
     *
     * The client authenticates with HTTP Basic, which OIDC Core names as the default, unless the
     * provider advertises only `client_secret_post`.
     *
     * @return array{id_token: string, access_token: string|null}
     *
     * @throws OidcException
     */
    public function exchange(string $code, string $verifier): array
    {
        $endpoint = $this->endpoint('token_endpoint');

        $form = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->settings->redirectUri(),
            'code_verifier' => $verifier,
        ];

        $request = Http::asForm()->acceptJson()->timeout($this->settings->timeout());

        if ($this->usesPostAuthentication()) {
            $form['client_id'] = $this->settings->clientId();
            $form['client_secret'] = $this->settings->clientSecret();
        } else {
            /*
             * RFC 6749 section 2.3.1 says the id and secret are form-encoded before they are
             * joined for Basic, so a secret containing `:` or `%` survives the trip.
             */
            $request = $request->withBasicAuth(
                urlencode($this->settings->clientId()),
                urlencode($this->settings->clientSecret()),
            );
        }

        $response = $this->send(fn (): Response => $request->post($endpoint, $form), 'token');

        $idToken = $response->json('id_token');

        if (! is_string($idToken) || $idToken === '') {
            throw new OidcException('The token response carried no id_token. Is the openid scope allowed for this client?');
        }

        $accessToken = $response->json('access_token');

        return [
            'id_token' => $idToken,
            'access_token' => is_string($accessToken) ? $accessToken : null,
        ];
    }

    /**
     * Verify an ID token and return its claims.
     *
     * The signature is checked against the provider's published keys before any claim is read,
     * and then each claim that the ID Token Validation section of OIDC Core requires the client
     * to check: the issuer, the audience, the authorized party when there is more than one
     * audience, the expiry, and the nonce this browser was given.
     *
     * @return array<string, mixed>
     *
     * @throws OidcException
     */
    public function verify(string $idToken, string $nonce): array
    {
        $header = $this->header($idToken);
        $algorithm = $header['alg'] ?? null;

        if (! is_string($algorithm) || ! in_array($algorithm, self::ALGORITHMS, true)) {
            throw new OidcException('The ID token is signed with an algorithm that is not accepted: '.json_encode($algorithm));
        }

        $kid = isset($header['kid']) && is_string($header['kid']) ? $header['kid'] : null;
        $keys = $this->keys($algorithm, false);

        /*
         * A kid that is not in the cached set is the normal sign of a key rotation, so the set is
         * fetched again once before the token is refused.
         */
        if ($kid !== null && ! isset($keys[$kid])) {
            $keys = $this->keys($algorithm, true);
        }

        $claims = $this->decode($idToken, $this->keyFor($keys, $kid));

        if (($claims['iss'] ?? null) !== $this->settings->issuer()) {
            throw new OidcException('The ID token issuer does not match OIDC_ISSUER.');
        }

        $audience = $claims['aud'] ?? null;
        $audiences = is_array($audience) ? $audience : [$audience];

        if (! in_array($this->settings->clientId(), $audiences, true)) {
            throw new OidcException('The ID token was not issued for this client id.');
        }

        $authorizedParty = $claims['azp'] ?? null;

        if ((count($audiences) > 1 || $authorizedParty !== null) && $authorizedParty !== $this->settings->clientId()) {
            throw new OidcException('The ID token names a different authorized party.');
        }

        if (! isset($claims['exp']) || ! is_numeric($claims['exp'])) {
            throw new OidcException('The ID token has no expiry.');
        }

        if (! is_string($claims['nonce'] ?? null) || ! hash_equals($nonce, $claims['nonce'])) {
            throw new OidcException('The ID token nonce does not match this sign-in.');
        }

        if (! is_string($claims['sub'] ?? null) || $claims['sub'] === '') {
            throw new OidcException('The ID token has no subject.');
        }

        return $claims;
    }

    /**
     * Where to send the browser to end the provider's session too, if the provider says.
     *
     * Returns null when the provider publishes no `end_session_endpoint` or cannot be reached,
     * because a local logout has already happened by then and should not be turned into an error.
     */
    public function endSessionUrl(string $idToken, string $postLogoutRedirect): ?string
    {
        try {
            $endpoint = $this->discovery()['end_session_endpoint'] ?? null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        if (! is_string($endpoint) || $endpoint === '') {
            return null;
        }

        $query = http_build_query([
            'id_token_hint' => $idToken,
            'client_id' => $this->settings->clientId(),
            'post_logout_redirect_uri' => $postLogoutRedirect,
        ], '', '&', PHP_QUERY_RFC3986);

        return $endpoint.(str_contains($endpoint, '?') ? '&' : '?').$query;
    }

    /**
     * The S256 code challenge for a verifier, as RFC 7636 section 4.2 defines it.
     */
    public static function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchDiscovery(): array
    {
        $issuer = $this->settings->issuer();
        $url = rtrim($issuer, '/').'/.well-known/openid-configuration';

        $document = $this->send(
            fn (): Response => Http::acceptJson()->timeout($this->settings->timeout())->get($url),
            'discovery',
        )->json();

        if (! is_array($document)) {
            throw new OidcException("The discovery document at {$url} is not JSON.");
        }

        /*
         * OIDC Discovery section 4.3: the issuer in the document must be identical to the one the
         * document was fetched for. A trailing slash is the usual difference, and the message says
         * which value to copy rather than leaving the operator to guess.
         */
        if (($document['issuer'] ?? null) !== $issuer) {
            throw new OidcException('The discovery document names the issuer '.json_encode($document['issuer'] ?? null).', which is not OIDC_ISSUER ('.json_encode($issuer).'). Set OIDC_ISSUER to the value the provider publishes.');
        }

        foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $required) {
            if (! is_string($document[$required] ?? null) || $document[$required] === '') {
                throw new OidcException("The discovery document has no {$required}.");
            }
        }

        return $document;
    }

    /**
     * @throws OidcException
     */
    private function endpoint(string $name): string
    {
        /** @var string $endpoint */
        $endpoint = $this->discovery()[$name];

        return $endpoint;
    }

    private function usesPostAuthentication(): bool
    {
        $methods = $this->discovery()['token_endpoint_auth_methods_supported'] ?? null;

        return is_array($methods)
            && in_array('client_secret_post', $methods, true)
            && ! in_array('client_secret_basic', $methods, true);
    }

    /**
     * The signing keys, parsed for the token's algorithm. Keys marked for encryption are left out,
     * because a provider may publish both kinds in one set.
     *
     * @return array<string, Key>
     */
    private function keys(string $algorithm, bool $refresh): array
    {
        $cacheKey = $this->cacheKey('jwks');

        if ($refresh) {
            Cache::forget($cacheKey);
        }

        /** @var array<string, mixed> $set */
        $set = Cache::remember($cacheKey, $this->settings->cacheSeconds(), function (): array {
            $set = $this->send(
                fn (): Response => Http::acceptJson()->timeout($this->settings->timeout())->get($this->endpoint('jwks_uri')),
                'jwks',
            )->json();

            if (! is_array($set) || ! is_array($set['keys'] ?? null)) {
                throw new OidcException('The provider JWKS is not a key set.');
            }

            return $set;
        });

        /** @var list<mixed> $candidates */
        $candidates = $set['keys'];

        $signing = array_values(array_filter(
            $candidates,
            static fn ($key): bool => is_array($key) && ($key['use'] ?? 'sig') === 'sig',
        ));

        try {
            return JWK::parseKeySet(['keys' => $signing], $algorithm);
        } catch (Throwable $e) {
            throw new OidcException('The provider JWKS could not be parsed: '.$e->getMessage(), 0, $e);
        }
    }

    /**
     * @param  array<string, Key>  $keys
     * @return Key|array<string, Key>
     */
    private function keyFor(array $keys, ?string $kid): Key|array
    {
        if ($kid !== null) {
            if (! isset($keys[$kid])) {
                throw new OidcException('The ID token is signed with a key the provider does not publish.');
            }

            return $keys;
        }

        /*
         * A token with no kid is acceptable only when the provider publishes exactly one key,
         * because otherwise there is no honest way to choose which key to check it against.
         */
        if (count($keys) !== 1) {
            throw new OidcException('The ID token names no key id and the provider publishes '.count($keys).' signing keys.');
        }

        return array_values($keys)[0];
    }

    /**
     * @param  Key|array<string, Key>  $key
     * @return array<string, mixed>
     */
    private function decode(string $idToken, Key|array $key): array
    {
        $previous = JWT::$leeway;
        JWT::$leeway = $this->settings->leeway();

        try {
            $payload = JWT::decode($idToken, $key);
        } catch (Throwable $e) {
            throw new OidcException('The ID token was refused: '.$e->getMessage(), 0, $e);
        } finally {
            JWT::$leeway = $previous;
        }

        /** @var array<string, mixed> $claims */
        $claims = json_decode((string) json_encode($payload), true);

        return $claims;
    }

    /**
     * @return array<string, mixed>
     */
    private function header(string $idToken): array
    {
        $parts = explode('.', $idToken);

        if (count($parts) !== 3) {
            throw new OidcException('The ID token is not a signed JWT.');
        }

        try {
            $header = json_decode(JWT::urlsafeB64Decode($parts[0]), true, 16, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            throw new OidcException('The ID token header is not readable.', 0, $e);
        }

        if (! is_array($header)) {
            throw new OidcException('The ID token header is not readable.');
        }

        return $header;
    }

    /**
     * @param  callable(): Response  $request
     */
    private function send(callable $request, string $what): Response
    {
        try {
            $response = $request();
        } catch (ConnectionException $e) {
            throw new OidcException("The provider could not be reached for {$what}: ".$e->getMessage(), 0, $e);
        }

        if (! $response->successful()) {
            $error = $response->json('error');

            throw new OidcException("The provider answered {$what} with HTTP {$response->status()}".(is_string($error) ? " ({$error})" : '').'.');
        }

        return $response;
    }

    private function cacheKey(string $what): string
    {
        return 'papyrus:oidc:'.$what.':'.sha1($this->settings->issuer());
    }
}
