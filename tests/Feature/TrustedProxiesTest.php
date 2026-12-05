<?php

namespace Tests\Feature;

use Illuminate\Http\Middleware\TrustProxies;
use Tests\TestCase;

/**
 * Optional reverse-proxy header trust controlled by `TRUSTED_PROXIES`.
 *
 * Desktop installs run directly on loopback with no reverse proxy in front, so forwarded headers
 * must stay ignored when `TRUSTED_PROXIES` is unset. Container deployments behind Nginx, Caddy, or
 * Traefik set `TRUSTED_PROXIES` so Laravel treats TLS-terminated requests as HTTPS (which also
 * drives HSTS in SecurityHeaders, secure session cookies, and passkey origins).
 *
 * Hits `/up` rather than a web page because SecurityHeaders is global middleware (see
 * `bootstrap/app.php`) and `/up` needs no database, keeping the test fast and immune to
 * `:memory:` SQLite resets across `refreshApplication()`.
 */
class TrustedProxiesTest extends TestCase
{
    protected function tearDown(): void
    {
        $this->setTrustedProxiesEnv(null);
        TrustProxies::at([]);

        parent::tearDown();
    }

    public function test_forwarded_https_header_is_ignored_when_trusted_proxies_is_unset(): void
    {
        $this->setTrustedProxiesEnv(null);
        TrustProxies::at([]);
        $this->refreshApplication();

        $this->withHeaders(['X-Forwarded-Proto' => 'https'])
            ->get('http://localhost/up')
            ->assertOk()
            ->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_forwarded_https_header_is_honored_when_trusted_proxies_is_wildcard(): void
    {
        $this->setTrustedProxiesEnv('*');
        $this->refreshApplication();

        $this->withHeaders(['X-Forwarded-Proto' => 'https'])
            ->get('http://localhost/up')
            ->assertOk()
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    }

    public function test_comma_separated_trusted_proxies_only_trusts_listed_addresses(): void
    {
        // RFC 5737 TEST-NET-1 documentation addresses, kept out of RFC1918 space.
        $this->setTrustedProxiesEnv('192.0.2.10, 192.0.2.20');
        $this->refreshApplication();

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])
            ->withHeaders(['X-Forwarded-Proto' => 'https'])
            ->get('http://localhost/up')
            ->assertOk()
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000');

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.99'])
            ->withHeaders(['X-Forwarded-Proto' => 'https'])
            ->get('http://localhost/up')
            ->assertOk()
            ->assertHeaderMissing('Strict-Transport-Security');
    }

    private function setTrustedProxiesEnv(?string $value): void
    {
        if ($value === null) {
            putenv('TRUSTED_PROXIES');
            unset($_ENV['TRUSTED_PROXIES'], $_SERVER['TRUSTED_PROXIES']);

            return;
        }

        putenv('TRUSTED_PROXIES='.$value);
        $_ENV['TRUSTED_PROXIES'] = $value;
        $_SERVER['TRUSTED_PROXIES'] = $value;
    }
}
