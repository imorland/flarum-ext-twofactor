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
use IanM\TwoFactor\Event\SecurityKeyAdded;
use IanM\TwoFactor\Services\SecurityKeyException;
use IanM\TwoFactor\Services\SecurityKeys;
use IanM\TwoFactor\Trait\TwoFactorAuthenticationTrait;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class CreateSecurityKeyController implements RequestHandlerInterface
{
    use TwoFactorAuthenticationTrait;

    public function __construct(
        protected SecurityKeys $securityKeys,
        protected TranslatorInterface $translator,
        protected Dispatcher $events
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertRegistered();

        if (! $this->twoFactorActive($actor)) {
            throw new ValidationException(['token' => $this->translator->trans('ianm-twofactor.forum.security_keys.two_factor_required')]);
        }

        $name = Arr::get((array) $request->getParsedBody(), 'name');
        $name = is_string($name) ? trim($name) : '';

        // Malformed UTF-8 can be stored but not sent back as JSON; PostgreSQL refuses NUL.
        if ($name === '' || ! mb_check_encoding($name, 'UTF-8') || preg_match('/\p{Cc}/u', $name) || mb_strlen($name) > 50) {
            throw new ValidationException(['name' => $this->translator->trans('ianm-twofactor.forum.security_keys.name_invalid')]);
        }

        try {
            // The challenge was only issued after a current code (see SecurityKeyRegistrationOptionsController).
            $key = $this->securityKeys->register($actor, $actor->twoFactor, $name, Arr::get((array) $request->getParsedBody(), 'credential'));
        } catch (SecurityKeyException $e) {
            throw new ValidationException(['credential' => $this->translator->trans('ianm-twofactor.forum.security_keys.'.$e->getMessage(), ['{count}' => SecurityKeys::MAX_KEYS])]);
        }

        $this->events->dispatch(new SecurityKeyAdded($actor, $key->name));

        return new JsonResponse([
            'id' => $key->id,
            'name' => $key->name,
            'createdAt' => $key->created_at->toIso8601String(),
            'lastUsedAt' => null,
        ], 201);
    }
}
