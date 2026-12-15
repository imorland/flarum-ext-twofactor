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

use Flarum\Http\RequestUtil;
use IanM\TwoFactor\Event\SecurityKeyRemoved;
use IanM\TwoFactor\Model\SecurityKey;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Removing a key only takes away a way in, so a session is enough, as it is to log out.
 */
class DeleteSecurityKeyController implements RequestHandlerInterface
{
    public function __construct(protected Dispatcher $events)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertRegistered();

        // Out of the column's range, PostgreSQL fails the query instead of finding nothing.
        $id = filter_var(Arr::get($request->getQueryParams(), 'id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);

        if ($id === false) {
            throw new ModelNotFoundException();
        }

        /** @var SecurityKey $key */
        $key = SecurityKey::query()
            ->where('user_id', $actor->id)
            ->findOrFail($id);

        $key->delete();

        $this->events->dispatch(new SecurityKeyRemoved($actor, $key->name));

        return new EmptyResponse(204);
    }
}
