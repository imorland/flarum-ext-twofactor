<?php

/*
 * This file is part of ianm/twofactor.
 *
 * Copyright (c) 2023 IanM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace IanM\TwoFactor\Job;

use Flarum\Notification\NotificationSyncer;
use Flarum\Queue\AbstractJob;
use IanM\TwoFactor\Event\BackupCodesRegenerated;
use IanM\TwoFactor\Event\DeviceChanged;
use IanM\TwoFactor\Event\Disabled;
use IanM\TwoFactor\Event\Enabled;
use IanM\TwoFactor\Event\SecurityKeyAdded;
use IanM\TwoFactor\Event\SecurityKeyRemoved;
use IanM\TwoFactor\Notification\TwoFactorStatusChangedBlueprint;

/**
 * The events serialize their users as identifiers: a user's loaded relations, such as its 2FA record with the
 * secret, must not end up in a stored queue payload.
 */
class SendNotifications extends AbstractJob
{
    public function __construct(public Enabled|Disabled|DeviceChanged|BackupCodesRegenerated|SecurityKeyAdded|SecurityKeyRemoved $event)
    {
    }

    public function handle(NotificationSyncer $notifications): void
    {
        $user = $this->event->user;

        $notifications->sync(new TwoFactorStatusChangedBlueprint($this->event), [$user]);
    }
}
