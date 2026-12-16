<?php

namespace Tests\Support;

use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/**
 * An OpenID Connect provider that exists only inside `Http::fake()`.
 *
 * The keys are real RSA keys made in the test, so the signature check runs against actual
 * cryptography rather than a stub that always says yes. Discovery, the JWKS and the token endpoint
 * are answered by the fake; the ID token the token endpoint returns is built per test from the
 * nonce the application really sent, so a test can change one claim and leave the rest valid.
 */
trait FakeOidcProvider
{
    protected const ISSUER = 'https://idp.example.test/application/o/papyrus/';

    protected const CLIENT_ID = 'papyrus-client';

    protected const CLIENT_SECRET = 'papyrus-secret';

    protected const KID = 'key-1';

    /**
     * @var array{private: string, n: string, e: string}|null
     */
    private static ?array $signingKey = null;

    /**
     * @var array{private: string, n: string, e: string}|null
     */
    private static ?array $otherKey = null;

    /**
     * Builds the ID token the next token response carries.
     *
     * @var (callable(): string)|null
     */
    private $idTokenFactory = null;

    /**
     * @var array<string, mixed>
     */
    private array $discoveryOverrides = [];

    /**
     * Whether the published key leaves out `alg`, which the JWK format allows.
     */
    private bool $keyWithoutAlg = false;

    protected function enableOidc(array $overrides = []): void
    {
        config([
            'papyrus.oidc.enabled' => true,
            'papyrus.oidc.issuer' => self::ISSUER,
            'papyrus.oidc.client_id' => self::CLIENT_ID,
            'papyrus.oidc.client_secret' => self::CLIENT_SECRET,
            ...collect($overrides)->mapWithKeys(fn ($value, $key) => ['papyrus.oidc.'.$key => $value])->all(),
        ]);

        $this->fakeProvider();
    }

    protected function fakeProvider(): void
    {
        $base = rtrim(self::ISSUER, '/');

        Http::fake([
            $base.'/.well-known/openid-configuration' => fn () => Http::response([
                'issuer' => self::ISSUER,
                'authorization_endpoint' => 'https://idp.example.test/authorize',
                'token_endpoint' => 'https://idp.example.test/token',
                'jwks_uri' => 'https://idp.example.test/jwks',
                'end_session_endpoint' => 'https://idp.example.test/end-session',
                'id_token_signing_alg_values_supported' => ['RS256'],
                ...$this->discoveryOverrides,
            ]),
            'https://idp.example.test/jwks' => fn () => Http::response(['keys' => [$this->jwk(self::signingKey(), self::KID)]]),
            'https://idp.example.test/token' => fn () => Http::response([
                'access_token' => 'access-token',
                'token_type' => 'Bearer',
                'id_token' => $this->idTokenFactory !== null ? ($this->idTokenFactory)() : '',
            ]),
        ]);
    }

    /**
     * Go to the provider and come back with valid claims plus `$claims`.
     *
     * @param  array<string, mixed>  $claims
     * @param  (callable(array<string, mixed>): string)|null  $sign  Builds the token from the claims, for tests that sign it wrongly.
     */
    protected function signInWith(array $claims = [], ?callable $sign = null, ?string $state = null): TestResponse
    {
        $authorize = $this->get(route('oidc.redirect'));
        $authorize->assertRedirect();

        parse_str((string) parse_url((string) $authorize->headers->get('Location'), PHP_URL_QUERY), $query);

        $this->idTokenFactory = function () use ($claims, $sign, $query): string {
            $payload = [
                ...$this->validClaims((string) $query['nonce']),
                ...$claims,
            ];

            $payload = array_filter($payload, fn ($value) => $value !== null);

            return $sign !== null ? $sign($payload) : $this->sign($payload);
        };

        return $this->get(route('oidc.callback', [
            'state' => $state ?? $query['state'],
            'code' => 'authorization-code',
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    protected function validClaims(string $nonce): array
    {
        return [
            'iss' => self::ISSUER,
            'aud' => self::CLIENT_ID,
            'sub' => 'subject-123',
            'iat' => time(),
            'exp' => time() + 300,
            'nonce' => $nonce,
            'email' => 'reader@example.test',
            'email_verified' => true,
            'name' => 'Sso Reader',
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function sign(array $payload, ?string $privateKey = null, string $kid = self::KID): string
    {
        return JWT::encode($payload, $privateKey ?? self::signingKey()['private'], 'RS256', $kid);
    }

    protected function otherPrivateKey(): string
    {
        return (self::$otherKey ??= self::makeKey())['private'];
    }

    /**
     * A key set as it looked before the provider rotated to the current key.
     *
     * @return array{keys: list<array<string, string>>}
     */
    protected function staleKeySet(): array
    {
        return ['keys' => [$this->jwk(self::$otherKey ??= self::makeKey(), 'old-key')]];
    }

    /**
     * Publish the signing key without `alg` and return it as a JWK.
     *
     * @return array<string, string>
     */
    protected function publishKeyWithoutAlg(): array
    {
        $this->keyWithoutAlg = true;

        return $this->jwk(self::signingKey(), self::KID);
    }

    protected function useDiscovery(array $overrides): void
    {
        $this->discoveryOverrides = $overrides;
    }

    /**
     * @return array{private: string, n: string, e: string}
     */
    private static function signingKey(): array
    {
        return self::$signingKey ??= self::makeKey();
    }

    /**
     * @return array{private: string, n: string, e: string}
     */
    private static function makeKey(): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $private);
        $details = openssl_pkey_get_details($key);

        return [
            'private' => $private,
            'n' => JWT::urlsafeB64Encode($details['rsa']['n']),
            'e' => JWT::urlsafeB64Encode($details['rsa']['e']),
        ];
    }

    /**
     * @param  array{private: string, n: string, e: string}  $key
     * @return array<string, string>
     */
    private function jwk(array $key, string $kid): array
    {
        $jwk = ['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => $kid, 'n' => $key['n'], 'e' => $key['e']];

        if ($this->keyWithoutAlg) {
            unset($jwk['alg']);
        }

        return $jwk;
    }
}
