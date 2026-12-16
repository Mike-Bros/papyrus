<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeOidcProvider;
use Tests\TestCase;

/**
 * What the login page offers when SSO is configured, and the password-login switch.
 */
class OidcLoginPageTest extends TestCase
{
    use FakeOidcProvider;
    use RefreshDatabase;

    public function test_the_login_page_offers_sso_beside_the_password_form(): void
    {
        $this->enableOidc();

        $this->get(route('login'))
            ->assertOk()
            ->assertSee('data-test="oidc-button"', false)
            ->assertSee(route('oidc.redirect'), false)
            ->assertSee(__('Sign in with SSO'))
            ->assertSee('data-test="login-button"', false);
    }

    public function test_the_button_label_is_configurable(): void
    {
        $this->enableOidc(['button_label' => 'Sign in with authentik']);

        $this->get(route('login'))->assertSee('Sign in with authentik');
    }

    public function test_auto_redirect_sends_the_login_page_to_the_provider(): void
    {
        $this->enableOidc(['auto_redirect' => true]);

        $this->get(route('login'))->assertRedirect(route('oidc.redirect'));
    }

    public function test_auto_redirect_shows_the_page_after_a_failed_sso_attempt(): void
    {
        $this->enableOidc(['auto_redirect' => true]);

        $this->withSession(['oidc_error' => 'Provider said no.'])
            ->get(route('login'))
            ->assertOk()
            ->assertSee('Provider said no.')
            ->assertSee('data-test="oidc-error"', false);
    }

    public function test_auto_redirect_can_be_bypassed_to_reach_the_password_form(): void
    {
        $this->enableOidc(['auto_redirect' => true]);

        $this->get(route('login', ['local' => 1]))
            ->assertOk()
            ->assertSee('data-test="login-button"', false);
    }

    public function test_auto_redirect_does_nothing_while_sso_is_off(): void
    {
        config(['papyrus.oidc.auto_redirect' => true]);

        $this->get(route('login'))->assertOk();
    }

    public function test_password_login_can_be_turned_off(): void
    {
        $this->enableOidc(['password_login' => false]);
        $user = User::factory()->create();

        $this->get(route('login'))
            ->assertOk()
            ->assertSee('data-test="oidc-button"', false)
            ->assertDontSee('data-test="login-button"', false)
            ->assertDontSee(route('password.request'), false);

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertNotFound();
        $this->assertGuest();

        $this->get(route('register'))->assertNotFound();
        $this->get(route('password.request'))->assertNotFound();
    }

    public function test_password_login_stays_on_unless_turned_off(): void
    {
        $this->enableOidc();
        $user = User::factory()->create();

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($user);
    }
}
