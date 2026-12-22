<?php

/*
 * This file is part of ianm/twofactor.
 *
 * Copyright (c) 2023 IanM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace IanM\TwoFactor\OAuth;

use Flarum\User\User;
use FoF\OAuth\Events\NativeSignInSuccessful;
use FoF\OAuth\Events\SigningInFromNativeApp;
use FoF\OAuth\NativeSignIn\NativeSignInException;
use IanM\TwoFactor\Contracts\TotpInterface;
use IanM\TwoFactor\Services\CodeVerificationThrottler;
use IanM\TwoFactor\Services\TwoFactorRestrictor;
use IanM\TwoFactor\Trait\TwoFactorAuthenticationTrait;

/**
 * Native apps sign in without a browser session, so {@see TwoFactorOAuthListener} never sees them.
 */
class NativeSignInListener
{
    use TwoFactorAuthenticationTrait;

    public function __construct(
        protected TotpInterface $totp,
        protected CodeVerificationThrottler $throttler,
        protected TwoFactorRestrictor $restrictor,
        protected DisabledProviderRegistry $disabledProviders
    ) {
    }

    public function handle(SigningInFromNativeApp $event): void
    {
        $user = $event->user;

        if (! $user) {
            return;
        }

        $this->assertSetUpIfRequired($user);

        if ($this->disabledProviders->isDisabled($event->provider) || ! $this->twoFactorActive($user)) {
            return;
        }

        $code = $this->codeFrom($event->request, 'twoFactorToken');

        if ($code === '') {
            throw new NativeSignInException('two_factor_required', 'Send the same request again with a two-factor code.');
        }

        if (! $this->throttler->attempt($user, $event->request)) {
            throw new NativeSignInException('too_many_attempts', 'Too many failed attempts. Try again later.', 429);
        }

        if (! $this->isTokenActive($code, $user)) {
            throw new NativeSignInException('two_factor_incorrect', 'The two-factor code is not correct.', failedAttempt: true);
        }

        $this->throttler->succeeded($user, $event->request);
    }

    /**
     * New members only have an account, and any groups they are given with it, by now.
     */
    public function handleSuccess(NativeSignInSuccessful $event): void
    {
        // fof/oauth deletes the forum token when a listener throws.
        $this->assertSetUpIfRequired($event->user);
    }

    /**
     * Only the forum's own pages ask members to set 2FA up, and an app never shows them.
     */
    protected function assertSetUpIfRequired(User $user): void
    {
        if ($this->restrictor->mustEnableTwoFactor($user)) {
            throw new NativeSignInException('two_factor_setup_required', 'Set up two-factor authentication on the forum first.', 403);
        }
    }
}
