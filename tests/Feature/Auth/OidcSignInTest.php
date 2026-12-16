<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Oidc\Provider;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeOidcProvider;
use Tests\TestCase;

/**
 * The OpenID Connect flow and the checks on the ID token.
 *
 * Every refusal test asserts that nobody is signed in and that no account was linked, because a
 * check that only changes the message on the page would pass a test that looked at the message.
 */
class OidcSignInTest extends TestCase
{
    use FakeOidcProvider;
    use RefreshDatabase;

    public function test_it_is_off_by_default(): void
    {
        $this->assertFalse((bool) config('papyrus.oidc.enabled'));

        $this->get(route('oidc.redirect'))->assertNotFound();
        $this->get(route('oidc.callback', ['state' => 'x', 'code' => 'y']))->assertNotFound();

        $this->get(route('login'))
            ->assertOk()
            ->assertDontSee('data-test="oidc-button"', false)
            ->assertSee('data-test="login-button"', false);
    }

    public function test_enabled_without_an_issuer_is_still_off(): void
    {
        config([
            'papyrus.oidc.enabled' => true,
            'papyrus.oidc.issuer' => '',
            'papyrus.oidc.client_id' => self::CLIENT_ID,
            'papyrus.oidc.client_secret' => self::CLIENT_SECRET,
            'papyrus.oidc.password_login' => false,
        ]);

        $this->get(route('oidc.redirect'))->assertNotFound();

        $user = User::factory()->create();

        $this->get(route('login'))->assertSee('data-test="login-button"', false);
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);
    }

    public function test_the_redirect_carries_state_nonce_and_a_pkce_challenge(): void
    {
        $this->enableOidc();

        $response = $this->get(route('oidc.redirect'));

        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith('https://idp.example.test/authorize?', $location);

        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $flow = session('oidc.flow');
        $this->assertSame('code', $query['response_type']);
        $this->assertSame(self::CLIENT_ID, $query['client_id']);
        $this->assertSame(route('oidc.callback'), $query['redirect_uri']);
        $this->assertSame('openid email profile', $query['scope']);
        $this->assertSame($flow['state'], $query['state']);
        $this->assertSame($flow['nonce'], $query['nonce']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame(Provider::challenge($flow['verifier']), $query['code_challenge']);
        $this->assertNotSame($flow['verifier'], $query['code_challenge']);
    }

    public function test_a_valid_id_token_signs_the_linked_reader_in(): void
    {
        $this->enableOidc();
        $user = User::factory()->create([
            'email' => 'reader@example.test',
        ]);
        $user->forceFill(['oidc_issuer' => self::ISSUER, 'oidc_subject' => 'subject-123'])->save();

        $this->signInWith()->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($user);
        $this->assertNull(session('oidc.flow'), 'the flow is single use');
        $this->assertIsString(session('oidc.id_token'));

        Http::assertSent(function (Request $request): bool {
            if ($request->url() !== 'https://idp.example.test/token') {
                return false;
            }

            $expected = 'Basic '.base64_encode(self::CLIENT_ID.':'.self::CLIENT_SECRET);

            return $request['grant_type'] === 'authorization_code'
                && $request['code'] === 'authorization-code'
                && $request['redirect_uri'] === route('oidc.callback')
                && is_string($request['code_verifier']) && strlen($request['code_verifier']) >= 43
                && $request->header('Authorization')[0] === $expected
                && ! isset($request['client_secret']);
        });
    }

    public function test_the_secret_is_posted_when_the_provider_only_takes_client_secret_post(): void
    {
        $this->useDiscovery(['token_endpoint_auth_methods_supported' => ['client_secret_post']]);
        $this->enableOidc();
        User::factory()->create(['email' => 'reader@example.test']);

        $this->signInWith();

        $this->assertAuthenticated();
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://idp.example.test/token'
            && $request['client_secret'] === self::CLIENT_SECRET
            && $request['client_id'] === self::CLIENT_ID
            && $request->header('Authorization') === []);
    }

    public function test_a_state_that_does_not_match_is_refused_before_any_code_is_exchanged(): void
    {
        $this->enableOidc();
        User::factory()->create(['email' => 'reader@example.test']);

        $this->signInWith(state: 'forged-state')
            ->assertRedirect(route('login'))
            ->assertSessionHas('oidc_error');

        $this->assertGuest();
        Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://idp.example.test/token');
    }

    public function test_a_callback_with_no_flow_in_the_session_is_refused(): void
    {
        $this->enableOidc();

        $this->get(route('oidc.callback', ['state' => 'anything', 'code' => 'code']))
            ->assertRedirect(route('login'))
            ->assertSessionHas('oidc_error');

        $this->assertGuest();
    }

    public function test_a_provider_error_is_refused(): void
    {
        $this->enableOidc();

        $this->get(route('oidc.redirect'));
        $state = session('oidc.flow')['state'];

        $this->get(route('oidc.callback', ['state' => $state, 'error' => 'access_denied']))
            ->assertRedirect(route('login'))
            ->assertSessionHas('oidc_error', __('Your identity provider did not approve the sign-in.'));

        $this->assertGuest();
    }

    public function test_a_nonce_that_does_not_match_is_refused(): void
    {
        $this->assertRefused(['nonce' => 'some-other-nonce']);
    }

    public function test_a_token_without_a_nonce_is_refused(): void
    {
        $this->assertRefused(['nonce' => null]);
    }

    public function test_a_token_signed_by_another_key_is_refused(): void
    {
        $this->assertRefused([], fn (array $claims): string => $this->sign($claims, $this->otherPrivateKey()));
    }

    public function test_a_token_with_a_tampered_payload_is_refused(): void
    {
        $this->assertRefused([], function (array $claims): string {
            [$header, , $signature] = explode('.', $this->sign($claims));
            $payload = JWT::urlsafeB64Encode((string) json_encode([...$claims, 'sub' => 'someone-else']));

            return $header.'.'.$payload.'.'.$signature;
        });
    }

    public function test_a_token_signed_with_the_client_secret_is_refused(): void
    {
        $this->assertRefused([], fn (array $claims): string => JWT::encode($claims, str_repeat(self::CLIENT_SECRET, 4), 'HS256', self::KID));
    }

    /**
     * The algorithm-confusion attack: an HS256 token keyed with the provider's public key, which
     * anyone can download, published without `alg` so the token's own header names the algorithm.
     * Measured: firebase/php-jwt 7.3 also refuses this, because it holds an RSA key as an OpenSSL
     * object rather than a string. The allowlist in Provider refuses it first so this does not
     * depend on that detail of the library.
     */
    public function test_an_hmac_token_keyed_with_the_public_key_is_refused(): void
    {
        $jwk = $this->publishKeyWithoutAlg();
        $material = JWK::parseKey($jwk, 'RS256')?->getKeyMaterial();
        $this->assertInstanceOf(\OpenSSLAsymmetricKey::class, $material);
        $publicKey = openssl_pkey_get_details($material)['key'];

        $this->assertRefused([], fn (array $claims): string => JWT::encode($claims, $publicKey, 'HS256', self::KID));
    }

    public function test_an_unsigned_token_is_refused(): void
    {
        $this->assertRefused([], function (array $claims): string {
            $header = JWT::urlsafeB64Encode((string) json_encode(['alg' => 'none', 'typ' => 'JWT']));

            return $header.'.'.JWT::urlsafeB64Encode((string) json_encode($claims)).'.';
        });
    }

    public function test_a_token_for_another_client_is_refused(): void
    {
        $this->assertRefused(['aud' => 'some-other-client']);
    }

    public function test_a_token_with_several_audiences_needs_this_client_as_the_authorized_party(): void
    {
        $this->assertRefused(['aud' => [self::CLIENT_ID, 'another-client']]);
    }

    public function test_a_token_from_another_issuer_is_refused(): void
    {
        $this->assertRefused(['iss' => 'https://elsewhere.example.test/']);
    }

    public function test_an_expired_token_is_refused(): void
    {
        $this->assertRefused(['iat' => time() - 900, 'exp' => time() - 600]);
    }

    public function test_a_token_with_no_expiry_is_refused(): void
    {
        $this->assertRefused(['exp' => null]);
    }

    public function test_a_discovery_document_for_another_issuer_is_refused(): void
    {
        $this->useDiscovery(['issuer' => 'https://idp.example.test/application/o/papyrus']);

        $this->enableOidc();

        $this->get(route('oidc.redirect'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('oidc_error');
    }

    public function test_a_rotated_key_is_fetched_again_rather_than_refused(): void
    {
        $this->enableOidc();
        $user = User::factory()->create(['email' => 'reader@example.test']);

        Cache::put('papyrus:oidc:jwks:'.sha1(self::ISSUER), $this->staleKeySet(), 3600);

        $this->signInWith();

        $this->assertAuthenticatedAs($user);
    }

    public function test_sso_skips_the_two_factor_challenge(): void
    {
        $this->enableOidc();
        $user = User::factory()->withTwoFactor()->create(['email' => 'reader@example.test']);

        $this->signInWith()->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($user);
        $this->assertNull(session('login.id'), 'no two-factor challenge was started');
    }

    public function test_logout_after_sso_ends_the_provider_session_too(): void
    {
        $this->enableOidc();
        User::factory()->create(['email' => 'reader@example.test']);
        $this->signInWith();
        $idToken = session('oidc.id_token');

        $response = $this->post(route('logout'));

        $this->assertGuest();
        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith('https://idp.example.test/end-session?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame($idToken, $query['id_token_hint']);
        $this->assertSame(route('login'), $query['post_logout_redirect_uri']);
    }

    public function test_provider_logout_can_be_turned_off(): void
    {
        $this->enableOidc(['provider_logout' => false]);
        User::factory()->create(['email' => 'reader@example.test']);
        $this->signInWith();

        $this->post(route('logout'))->assertRedirect(route('home'));
        $this->assertGuest();
    }

    public function test_a_password_session_logs_out_locally(): void
    {
        $this->enableOidc();

        $this->actingAs(User::factory()->create())
            ->post(route('logout'))
            ->assertRedirect(route('home'));

        $this->assertGuest();
    }

    /**
     * @param  array<string, mixed>  $claims
     * @param  (callable(array<string, mixed>): string)|null  $sign
     */
    private function assertRefused(array $claims, ?callable $sign = null): void
    {
        $this->enableOidc();
        $user = User::factory()->create(['email' => 'reader@example.test']);

        $this->signInWith($claims, $sign)
            ->assertRedirect(route('login'))
            ->assertSessionHas('oidc_error', __('Sign-in with your identity provider failed. Try again, or ask the install owner to check the server log.'));

        $this->assertGuest();
        $this->assertNull($user->fresh()->oidc_subject);
    }
}
