<?php

/*
 * This file is part of ianm/twofactor.
 *
 * Copyright (c) 2023 IanM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace IanM\TwoFactor\Event;

use Flarum\User\User;
use Illuminate\Queue\SerializesModels;

/**
 * Queued with the notification job, so the user goes in as an identifier rather than with its loaded relations, which hold the TOTP secret.
 */
class BackupCodesRegenerated
{
    use SerializesModels;

    public function __construct(public User $user)
    {
    }
}
