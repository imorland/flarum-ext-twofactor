<?php

/*
 * This file is part of ianm/twofactor.
 *
 * Copyright (c) 2023 IanM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace IanM\TwoFactor\Api\Controller;

use Flarum\Foundation\ValidationException;
use Flarum\Http\RequestUtil;
use Flarum\Locale\TranslatorInterface;
use Flarum\Post\Exception\FloodingException;
use Flarum\User\User;
use IanM\TwoFactor\Contracts\TotpInterface;
use IanM\TwoFactor\Services\CodeVerificationThrottler;
use IanM\TwoFactor\Services\SecurityKeys;
use IanM\TwoFactor\Trait\TwoFactorAuthenticationTrait;
use Laminas\Diactoros\Response\JsonResponse;
use IanM\TwoFactor\Services\SecurityKeyException;
use OTPHP\TOTP;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class SecurityKeyRegistrationOptionsController implements RequestHandlerInterface
{
    use TwoFactorAuthenticationTrait;

    public function __construct(
        protected TotpInterface $totp,
        protected SecurityKeys $securityKeys,
        protected CodeVerificationThrottler $throttler,
        protected TranslatorInterface $translator
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertRegistered();

        // Keys are a second way in next to the app, which stays the way to recover.
        if (! $this->twoFactorActive($actor)) {
            throw new ValidationException(['token' => $this->translator->trans('ianm-twofactor.forum.security_keys.two_factor_required')]);
        }

        if ($this->securityKeys->keysFor($actor)->count() >= SecurityKeys::MAX_KEYS) {
            throw new ValidationException(['name' => $this->translator->trans('ianm-twofactor.forum.security_keys.too_many', ['{count}' => SecurityKeys::MAX_KEYS])]);
        }

        // A stolen session must not be enough to add a way in. Checked before the
        // browser's prompt, so a code that expires during it can't strand a new key.
        $this->assertCurrentCode($actor, $request);

        try {
            return new JsonResponse($this->securityKeys->registrationOptions($actor, $actor->twoFactor));
        } catch (SecurityKeyException $e) {
            throw new ValidationException(['token' => $this->translator->trans('ianm-twofactor.forum.security_keys.'.$e->getMessage())]);
        }
    }

    protected function assertCurrentCode(User $user, ServerRequestInterface $request): void
    {
        $code = $this->codeFrom($request);

        if ($code === '') {
            throw new ValidationException(['token' => $this->translator->trans('ianm-twofactor.forum.security.current_token_required')]);
        }

        if (! $this->throttler->attempt($user, $request)) {
            throw new FloodingException();
        }

        // Not a backup code: one leaked code must not be enough to add a lasting way in.
        $valid = SecurityKeys::isAssertion($code)
            ? $this->securityKeys->verify($user, $code)
            : TOTP::createFromSecret($user->twoFactor->secret)->verify($code, null, 10);

        if (! $valid) {
            throw new ValidationException(['token' => $this->translator->trans('ianm-twofactor.forum.log_in.two_factor_incorrect_message')]);
        }

        $this->throttler->succeeded($user, $request);
    }
}
