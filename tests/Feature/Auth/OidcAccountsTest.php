<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeOidcProvider;
use Tests\TestCase;

/**
 * Which account a verified SSO identity becomes, and which role it carries.
 */
class OidcAccountsTest extends TestCase
{
    use FakeOidcProvider;
    use RefreshDatabase;

    public function test_an_existing_account_is_linked_by_a_verified_email(): void
    {
        $this->enableOidc();
        $user = User::factory()->unverified()->create(['email' => 'reader@example.test']);

        $this->signInWith(['email' => 'Reader@Example.test'])
            ->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($user);
        $user->refresh();
        $this->assertSame(self::ISSUER, $user->oidc_issuer);
        $this->assertSame('subject-123', $user->oidc_subject);
        $this->assertNotNull($user->email_verified_at, 'the provider vouched for the address');
        $this->assertSame(1, User::query()->count());
    }

    public function test_an_unverified_email_is_not_linked(): void
    {
        $this->enableOidc(['allow_registration' => true]);
        $user = User::factory()->create(['email' => 'reader@example.test']);

        $this->signInWith(['email_verified' => false])
            ->assertRedirect(route('login'))
            ->assertSessionHas('oidc_error', __('An account with this email address already exists, but your identity provider has not verified the address, so it was not linked.'));

        $this->assertGuest();
        $this->assertNull($user->fresh()->oidc_subject);
        $this->assertSame(1, User::query()->count());
    }

    public function test_a_missing_email_verified_claim_counts_as_unverified(): void
    {
        $this->enableOidc();
        $user = User::factory()->create(['email' => 'reader@example.test']);

        $this->signInWith(['email_verified' => null])->assertSessionHas('oidc_error');

        $this->assertGuest();
        $this->assertNull($user->fresh()->oidc_subject);
    }

    public function test_the_string_true_counts_as_verified(): void
    {
        $this->enableOidc();
        $user = User::factory()->create(['email' => 'reader@example.test']);

        $this->signInWith(['email_verified' => 'true']);

        $this->assertAuthenticatedAs($user);
    }

    public function test_the_issuer_and_subject_win_over_the_email(): void
    {
        $this->enableOidc();
        $linked = User::factory()->create(['email' => 'old-address@example.test']);
        $linked->forceFill(['oidc_issuer' => self::ISSUER, 'oidc_subject' => 'subject-123'])->save();
        User::factory()->create(['email' => 'reader@example.test']);

        $this->signInWith(['email' => 'reader@example.test']);

        $this->assertAuthenticatedAs($linked);
    }

    public function test_an_account_linked_to_another_subject_is_not_relinked(): void
    {
        $this->enableOidc();
        $user = User::factory()->create(['email' => 'reader@example.test']);
        $user->forceFill(['oidc_issuer' => self::ISSUER, 'oidc_subject' => 'someone-else'])->save();

        $this->signInWith()->assertSessionHas('oidc_error');

        $this->assertGuest();
        $this->assertSame('someone-else', $user->fresh()->oidc_subject);
    }

    public function test_a_new_identity_is_refused_while_registration_is_off(): void
    {
        $this->enableOidc();
        User::factory()->create(['email' => 'somebody@example.test']);

        $this->signInWith()
            ->assertRedirect(route('login'))
            ->assertSessionHas('oidc_error', __('There is no Papyrus account for this sign-in. Ask the install owner to create one.'));

        $this->assertGuest();
        $this->assertSame(1, User::query()->count());
    }

    public function test_a_new_identity_gets_an_account_when_registration_is_on(): void
    {
        config(['papyrus.deployment_mode' => 'shared']);
        $this->enableOidc(['allow_registration' => true]);
        $owner = User::factory()->create(['email' => 'owner@example.test']);

        $this->signInWith()->assertRedirect(route('dashboard', absolute: false));

        $user = User::query()->where('email', 'reader@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('Sso Reader', $user->name);
        $this->assertSame(self::ISSUER, $user->oidc_issuer);
        $this->assertSame('subject-123', $user->oidc_subject);
        $this->assertNotNull($user->email_verified_at);
        $this->assertSame(User::ROLE_READER, $user->role);
        $this->assertSame(User::ROLE_INSTALL_OWNER, $owner->fresh()->role);
    }

    public function test_an_unverified_new_account_in_shared_mode_still_has_to_verify(): void
    {
        config(['papyrus.deployment_mode' => 'shared']);
        $this->enableOidc(['allow_registration' => true]);
        User::factory()->create();

        $this->signInWith(['email_verified' => false]);

        $user = User::query()->where('email', 'reader@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertNull($user->email_verified_at);
    }

    public function test_the_first_account_on_an_empty_install_becomes_the_owner(): void
    {
        $this->enableOidc(['allow_registration' => true]);

        $this->signInWith();

        $user = User::query()->sole();
        $this->assertAuthenticatedAs($user);
        $this->assertTrue($user->isInstallOwner());
    }

    public function test_single_mode_does_not_get_a_second_reader_through_sso(): void
    {
        $this->assertSame('single', config('papyrus.deployment_mode'));
        $this->enableOidc(['allow_registration' => true]);
        User::factory()->create(['email' => 'owner@example.test']);

        $this->signInWith()
            ->assertSessionHas('oidc_error', __('This install is for a single reader and already has one, so no new account was made.'));

        $this->assertGuest();
        $this->assertSame(1, User::query()->count());
    }

    public function test_a_new_account_needs_an_email(): void
    {
        config(['papyrus.deployment_mode' => 'shared']);
        $this->enableOidc(['allow_registration' => true]);

        $this->signInWith(['email' => null])
            ->assertSessionHas('oidc_error', __('Your identity provider did not share an email address, and a new account needs one.'));

        $this->assertGuest();
        $this->assertSame(0, User::query()->count());
    }

    public function test_a_new_account_in_the_admin_group_is_an_owner(): void
    {
        config(['papyrus.deployment_mode' => 'shared']);
        $this->enableOidc(['allow_registration' => true, 'admin_group' => 'authentik Admins']);
        User::factory()->create();

        $this->signInWith(['groups' => ['readers', 'authentik Admins']]);

        $this->assertTrue(User::query()->where('email', 'reader@example.test')->sole()->isInstallOwner());
    }

    public function test_a_reader_in_the_admin_group_is_promoted(): void
    {
        $this->enableOidc(['admin_group' => 'authentik Admins']);
        User::factory()->create(['email' => 'owner@example.test']);
        $reader = User::factory()->create(['email' => 'reader@example.test']);
        $this->assertFalse($reader->fresh()->isInstallOwner());

        $this->signInWith(['groups' => ['authentik Admins']]);

        $this->assertTrue($reader->fresh()->isInstallOwner());
    }

    public function test_an_owner_who_left_the_admin_group_is_demoted_when_another_owner_remains(): void
    {
        $this->enableOidc(['admin_group' => 'authentik Admins']);
        $other = User::factory()->create(['email' => 'owner@example.test']);
        $other->forceFill(['role' => User::ROLE_INSTALL_OWNER])->save();
        $user = User::factory()->create(['email' => 'reader@example.test']);
        $user->forceFill(['role' => User::ROLE_INSTALL_OWNER])->save();

        $this->signInWith(['groups' => ['readers']]);

        $this->assertAuthenticatedAs($user);
        $this->assertFalse($user->fresh()->isInstallOwner());
        $this->assertTrue($other->fresh()->isInstallOwner());
    }

    public function test_the_only_owner_is_never_demoted(): void
    {
        $this->enableOidc(['admin_group' => 'authentik Admins']);
        $user = User::factory()->create(['email' => 'reader@example.test']);
        $user->forceFill(['role' => User::ROLE_INSTALL_OWNER])->save();
        User::factory()->create(['email' => 'another-reader@example.test']);

        $this->signInWith(['groups' => ['readers']]);

        $this->assertTrue($user->fresh()->isInstallOwner());
    }

    public function test_a_token_without_the_groups_claim_leaves_the_role_alone(): void
    {
        $this->enableOidc(['admin_group' => 'authentik Admins']);
        User::factory()->create(['email' => 'owner@example.test'])->forceFill(['role' => User::ROLE_INSTALL_OWNER])->save();
        $user = User::factory()->create(['email' => 'reader@example.test']);
        $user->forceFill(['role' => User::ROLE_INSTALL_OWNER])->save();

        $this->signInWith();

        $this->assertTrue($user->fresh()->isInstallOwner());
    }

    public function test_the_groups_claim_name_and_a_dotted_path_are_configurable(): void
    {
        $this->enableOidc(['admin_group' => 'papyrus-admin', 'groups_claim' => 'realm_access.roles']);
        User::factory()->create(['email' => 'owner@example.test']);
        $reader = User::factory()->create(['email' => 'reader@example.test']);

        $this->signInWith(['realm_access' => ['roles' => ['papyrus-admin']]]);

        $this->assertTrue($reader->fresh()->isInstallOwner());
    }

    public function test_without_an_admin_group_roles_are_not_touched(): void
    {
        $this->enableOidc();
        User::factory()->create(['email' => 'owner@example.test']);
        $reader = User::factory()->create(['email' => 'reader@example.test']);

        $this->signInWith(['groups' => ['authentik Admins']]);

        $this->assertFalse($reader->fresh()->isInstallOwner());
    }
}
