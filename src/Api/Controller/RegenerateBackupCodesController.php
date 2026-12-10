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
use IanM\TwoFactor\Contracts\TotpInterface;
use IanM\TwoFactor\Event\BackupCodesRegenerated;
use IanM\TwoFactor\Services\BackupCodeGenerator;
use IanM\TwoFactor\Services\CodeVerificationThrottler;
use IanM\TwoFactor\Trait\TwoFactorAuthenticationTrait;
use Illuminate\Contracts\Events\Dispatcher;
use Laminas\Diactoros\Response\JsonResponse;
use OTPHP\TOTP;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class RegenerateBackupCodesController implements RequestHandlerInterface
{
    use TwoFactorAuthenticationTrait;

    public function __construct(
        protected TotpInterface $totp,
        protected BackupCodeGenerator $backupCodeGenerator,
        protected Dispatcher $events,
        protected CodeVerificationThrottler $throttler,
        protected TranslatorInterface $translator
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertRegistered();

        if (! $this->twoFactorActive($actor)) {
            throw new ValidationException(['token' => $this->translator->trans('ianm-twofactor.forum.security.two_factor_disabled')]);
        }

        $token = $this->codeFrom($request);

        if ($token !== '' && ! $this->throttler->attempt($actor, $request)) {
            throw new FloodingException();
        }

        // Only the authenticator: someone holding one leaked backup code must not be able to replace the others.
        if ($token === '' || ! TOTP::createFromSecret($actor->twoFactor->secret)->verify($token, null, 10)) {
            throw new ValidationException(['token' => $this->translator->trans('ianm-twofactor.forum.security.regenerate_backup_codes_invalid_token')]);
        }

        $this->throttler->succeeded($actor, $request);

        $backupCodes = $this->backupCodeGenerator->generate($actor);

        $this->events->dispatch(new BackupCodesRegenerated($actor));

        return new JsonResponse([
            'success' => true,
            'backupCodes' => $backupCodes,
        ]);
    }
}
