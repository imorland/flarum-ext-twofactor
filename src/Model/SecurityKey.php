<?php

/*
 * This file is part of ianm/twofactor.
 *
 * Copyright (c) 2023 IanM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace IanM\TwoFactor\Model;

use Flarum\Database\AbstractModel;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $user_id
 * @property int $two_factor_id
 * @property string $name
 * @property string $credential_id base64url
 * @property string $credential_hash SHA-256 of the raw credential ID, hex
 * @property string $public_key PEM
 * @property int $sign_count
 * @property \Carbon\Carbon $created_at
 * @property \Carbon\Carbon|null $last_used_at
 */
class SecurityKey extends AbstractModel
{
    protected $table = 'two_factor_security_keys';

    public $timestamps = false;

    public $casts = [
        'sign_count' => 'integer',
        'created_at' => 'datetime',
        'last_used_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function hashCredentialId(string $rawId): string
    {
        return hash('sha256', $rawId);
    }
}
