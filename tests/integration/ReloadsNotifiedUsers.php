<?php

/*
 * This file is part of ianm/twofactor.
 *
 * Copyright (c) 2023 IanM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace IanM\TwoFactor\Tests\integration;

/**
 * The 2FA events serialize their users as identifiers, so each job in a notification's chain reloads the user,
 * inside the request on the sync queue: a fixed number per notification, not one per record.
 */
trait ReloadsNotifiedUsers
{
    protected function allowedRepeatedQueries(): array
    {
        // Matched from the table name on, so a table prefix still matches.
        return ['users"."id" = ? limit ?', 'users`.`id` = ? limit ?'];
    }
}
