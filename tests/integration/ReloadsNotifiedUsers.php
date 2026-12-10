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
 * BackupCodesRegenerated serializes its user as an identifier, so each job in its notification chain reloads the
 * user, inside the request on the sync queue: a fixed number per notification, not one per record.
 */
trait ReloadsNotifiedUsers
{
    protected function allowedRepeatedQueries(): array
    {
        // Matched from the table name on, so a table prefix still matches.
        return ['users" where "', 'users` where `'];
    }
}
