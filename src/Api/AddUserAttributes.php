<?php

/*
 * This file is part of ianm/twofactor.
 *
 * Copyright (c) 2023 IanM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace IanM\TwoFactor\Api;

use Flarum\Api\Context;
use Flarum\Api\Resource\UserResource;
use Flarum\Api\Schema;
use Flarum\User\User;
use IanM\TwoFactor\Model\SecurityKey;
use IanM\TwoFactor\Services\BackupCodeGenerator;
use IanM\TwoFactor\Services\SecurityKeys;
use IanM\TwoFactor\Services\TwoFactorRestrictor;
use IanM\TwoFactor\Trait\TwoFactorAuthenticationTrait;

class AddUserAttributes
{
    use TwoFactorAuthenticationTrait;

    public function __construct(
        protected TwoFactorRestrictor $restrictor,
        protected BackupCodeGenerator $backupCodeGenerator,
        protected SecurityKeys $securityKeys
    ) {
    }

    public function __invoke(): array
    {
        return [
            Schema\Relationship\ToOne::make('twoFactor')
                ->type('two-factor')
                ->includable()
                // The status attributes below read the relation, so it is loaded in full.
                ->withoutRelatedScope()
                ->get(function (User $user, Context $context) {
                    return $this->canSeeWhetherEnabled($user, $context) ? $user->twoFactor : null;
                }),

            Schema\Boolean::make('twoFactorEnabled')
                ->get(function (User $user): bool {
                    return $this->twoFactorActive($user);
                })
                ->visible(fn (User $user, Context $context): bool => $this->canSeeWhetherEnabled($user, $context)),

            // Whether the actor can disable this user's 2FA. A group's 2FA requirement only stops users disabling their own.
            Schema\Boolean::make('canDisable2FA')
                ->get(function (User $user, Context $context): bool {
                    return $this->restrictor->canDisable2FAFor($context->getActor(), $user);
                })
                ->visible(function (User $user, Context $context): bool {
                    // It reads the user's groups, which other endpoints don't load for every user they include.
                    return $user->id === $context->getActor()->id
                        || ($context->collection instanceof UserResource && $context->getActor()->can('ianm-twofactor.manageOthers'));
                }),

            Schema\Boolean::make('mustEnable2FA')
                ->get(function (User $user): bool {
                    return $this->restrictor->mustEnableTwoFactor($user);
                })
                ->visible(function (User $user, Context $context): bool {
                    return $user->id === $context->getActor()->id;
                }),

            Schema\Integer::make('backupCodesRemaining')
                ->get(function (User $user): int {
                    return $this->backupCodeGenerator->getRemainingBackupCodes($user);
                })
                ->visible(fn (User $user, Context $context): bool => $this->canSeeStatus($user, $context)),

            Schema\Arr::make('twoFactorSecurityKeys')
                ->get(function (User $user): array {
                    return $this->securityKeys->keysFor($user)->map(fn (SecurityKey $key) => [
                        'id' => $key->id,
                        'name' => $key->name,
                        'createdAt' => $key->created_at->toIso8601String(),
                        'lastUsedAt' => $key->last_used_at?->toIso8601String(),
                    ])->values()->all();
                })
                // Only the security page reads it, and the actor is in every page's payload.
                ->visible(fn (User $user, Context $context): bool => $context->showing(UserResource::class)
                    && $user->id === $context->getActor()->id
                    && $this->twoFactorActive($user)),
        ];
    }

    protected function canSeeWhetherEnabled(User $user, Context $context): bool
    {
        return $this->canSeeStatus($user, $context) || $context->getActor()->can('ianm-twofactor.manageOthers');
    }

    protected function canSeeStatus(User $user, Context $context): bool
    {
        $actor = $context->getActor();

        return $user->id === $actor->id || $actor->can('ianm-twofactor.seeTwoFactorStatus');
    }
}
