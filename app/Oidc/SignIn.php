<?php

namespace App\Oidc;

use App\Models\User;
use App\Support\Deployment;
use App\Support\Registration;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Str;

/**
 * Turn verified ID token claims into a Papyrus account.
 *
 * ## The order accounts are matched in
 *
 * 1. The provider's issuer and subject. That pair is the provider's own stable name for a person,
 *    so once an account is linked nothing else is consulted, and a changed email address at the
 *    provider does not move the sign-in to a different account.
 * 2. The email address, only when the provider says `email_verified` is true. This is how an
 *    account that was made with a password is linked the first time its owner uses SSO, and it
 *    keeps that account's library. Without the verified flag, anybody who can set an arbitrary
 *    address on an account at the provider could take over the Papyrus account with that address,
 *    so an unverified match is refused rather than linked.
 * 3. A new account, only when `OIDC_ALLOW_REGISTRATION` is on, and in `single` mode only while the
 *    install has no account yet, because that mode exists to guarantee one reader.
 *
 * ## Roles
 *
 * When `OIDC_ADMIN_GROUP` is set the group decides the install owner role on every SSO sign-in, in
 * both directions: a member is promoted and a non-member is demoted. Two cases leave the role
 * alone, because acting on them could lock everyone out of the install's settings: a token with no
 * groups claim at all (the scope or the mapping is missing, which says nothing about membership),
 * and a demotion that would leave the install with no owner.
 */
final class SignIn
{
    public function __construct(
        private readonly Settings $settings,
        private readonly Registration $registration,
        private readonly Deployment $deployment,
        private readonly LockProvider $locks,
    ) {}

    /**
     * @param  array<string, mixed>  $claims  Claims from an ID token that has already been verified.
     *
     * @throws SignInRefused
     */
    public function user(array $claims): User
    {
        $issuer = $this->settings->issuer();
        $subject = (string) $claims['sub'];
        $email = $this->email($claims);
        $emailVerified = $this->emailVerified($claims);

        $user = User::query()
            ->where('oidc_issuer', $issuer)
            ->where('oidc_subject', $subject)
            ->first();

        if ($user === null && $email !== null) {
            $user = $this->link($email, $emailVerified, $issuer, $subject);
        }

        $user ??= $this->create($claims, $email, $emailVerified, $issuer, $subject);

        $this->syncRole($user, $claims);

        return $user;
    }

    private function link(string $email, bool $emailVerified, string $issuer, string $subject): ?User
    {
        $existing = User::query()->where('email', $email)->first();

        if ($existing === null) {
            return null;
        }

        if (! $emailVerified) {
            throw new SignInRefused(__('An account with this email address already exists, but your identity provider has not verified the address, so it was not linked.'));
        }

        if ($existing->oidc_subject !== null) {
            throw new SignInRefused(__('The account with this email address is already linked to a different single sign-on identity.'));
        }

        $existing->forceFill([
            'oidc_issuer' => $issuer,
            'oidc_subject' => $subject,
            'email_verified_at' => $existing->email_verified_at ?? now(),
        ])->save();

        return $existing;
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function create(array $claims, ?string $email, bool $emailVerified, string $issuer, string $subject): User
    {
        if (! $this->settings->allowsRegistration()) {
            throw new SignInRefused(__('There is no Papyrus account for this sign-in. Ask the install owner to create one.'));
        }

        if ($email === null) {
            throw new SignInRefused(__('Your identity provider did not share an email address, and a new account needs one.'));
        }

        if (! $this->registration->claim()) {
            throw new SignInRefused(__('This install is for a single reader and already has one, so no new account was made.'));
        }

        try {
            return $this->registration->createAccount(function () use ($claims, $email, $emailVerified, $issuer, $subject): User {
                $user = User::create([
                    'name' => $this->name($claims, $email),
                    'email' => $email,
                    /*
                     * The account needs a password column value and nobody will ever type this one.
                     * The reader can set a real one with the reset link if they want password login.
                     */
                    'password' => Str::password(64),
                ]);

                /*
                 * Verified when the provider vouches for the address, and in `single` mode for the
                 * reason CreateNewUser gives: a one-reader install has no one to verify against.
                 */
                $user->forceFill([
                    'oidc_issuer' => $issuer,
                    'oidc_subject' => $subject,
                    'email_verified_at' => $emailVerified || $this->deployment->isSingle() ? now() : null,
                ])->save();

                return $user;
            }, $this->adminMembership($claims) === true);
        } finally {
            $this->registration->releaseClaim();
        }
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function syncRole(User $user, array $claims): void
    {
        $member = $this->adminMembership($claims);

        if ($member === null || $member === $user->isInstallOwner()) {
            return;
        }

        if ($member) {
            $user->forceFill(['role' => User::ROLE_INSTALL_OWNER])->save();

            return;
        }

        /*
         * Under the same lock `Registration::createAccount()` holds while it settles the owner, so
         * two concurrent demotions cannot each see the other as the remaining owner.
         */
        $this->locks
            ->lock(Registration::OWNER_LOCK, Registration::LOCK_SECONDS)
            ->block(Registration::LOCK_SECONDS, function () use ($user): void {
                $otherOwners = User::query()
                    ->where('role', User::ROLE_INSTALL_OWNER)
                    ->whereKeyNot($user->getKey())
                    ->exists();

                if ($otherOwners) {
                    $user->forceFill(['role' => User::ROLE_READER])->save();
                }
            });
    }

    /**
     * Whether the token says this person is in the admin group, or null when it cannot say.
     *
     * Null when no admin group is configured, and when the groups claim is absent from the token.
     * The claim name may be a dotted path, such as `realm_access.roles` for Keycloak realm roles.
     * A provider that sends a single group as a string is read as a one-item list.
     *
     * @param  array<string, mixed>  $claims
     */
    private function adminMembership(array $claims): ?bool
    {
        $group = $this->settings->adminGroup();

        if ($group === '') {
            return null;
        }

        $claim = $this->settings->groupsClaim();
        $groups = array_key_exists($claim, $claims) ? $claims[$claim] : data_get($claims, $claim);

        if (is_string($groups)) {
            $groups = [$groups];
        }

        if (! is_array($groups)) {
            return null;
        }

        return in_array($group, $groups, true);
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function email(array $claims): ?string
    {
        $email = $claims['email'] ?? null;

        if (! is_string($email) || filter_var(trim($email), FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        /*
         * Lowercased because Fortify stores and looks up addresses lowercased
         * (`lowercase_usernames` in config/fortify.php), so a mixed-case claim would otherwise miss
         * the account it belongs to.
         */
        return Str::lower(trim($email));
    }

    /**
     * Some providers send the flag as the string "true", which is still the provider saying yes.
     *
     * @param  array<string, mixed>  $claims
     */
    private function emailVerified(array $claims): bool
    {
        $verified = $claims['email_verified'] ?? null;

        return $verified === true || $verified === 'true';
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function name(array $claims, string $email): string
    {
        foreach (['name', 'preferred_username', 'nickname'] as $key) {
            $value = $claims[$key] ?? null;

            if (is_string($value) && trim($value) !== '') {
                return Str::limit(trim($value), 255, '');
            }
        }

        return Str::before($email, '@');
    }
}
