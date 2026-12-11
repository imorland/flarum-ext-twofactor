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

use Flarum\Http\Controller\AbstractHtmlController;
use Flarum\Http\RequestUtil;
use Flarum\User\User;
use FoF\OAuth\Controllers\AbstractOAuthController;
use IanM\TwoFactor\Services\SecurityKeys;
use Illuminate\Contracts\Cache\Store as CacheStore;
use Illuminate\Contracts\Support\Renderable;
use Illuminate\Contracts\View\Factory;
use Illuminate\Session\Store;
use Illuminate\Support\Arr;
use Psr\Http\Message\ServerRequestInterface;

class TwoFactorOAuthController extends AbstractHtmlController
{
    public function __construct(protected Factory $view, protected SecurityKeys $securityKeys, protected CacheStore $cache)
    {
    }

    protected function render(ServerRequestInterface $request): Renderable|string
    {
        return $this->view->make('ianm-two-factor::oauth.verify')
            ->with('csrfToken', $request->getAttribute('session')->token())
            ->with('actorClass', RequestUtil::getActorHtmlClass($request))
            ->with('securityKeyOptions', $this->securityKeyOptions($request->getAttribute('session')));
    }

    /**
     * Only offered once fof/oauth has matched this session to a user.
     */
    protected function securityKeyOptions(Store $session): ?array
    {
        $oauthData = $this->cache->get(AbstractOAuthController::SESSION_OAUTH_DATA.'_'.$session->getId());
        $userId = is_array($oauthData) ? Arr::get($oauthData, 'userId') : null;
        $user = $userId ? User::find($userId) : null;

        return $user ? $this->securityKeys->assertionOptions($user) : null;
    }
}
