<?php

/*
 * This file is part of ianm/twofactor.
 *
 * Copyright (c) 2023 IanM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace IanM\TwoFactor\Data;

use Flarum\Gdpr\Data\Type;
use IanM\TwoFactor\Model\SecurityKey;
use IanM\TwoFactor\Model\TwoFactor;
use Illuminate\Support\Arr;

class TwoFactorData extends Type
{
    public function export(): ?array
    {
        $record = TwoFactor::query()
            ->where('user_id', $this->user->id)
            ->first();

        if ($record) {
            $keys = SecurityKey::query()
                ->where('user_id', $this->user->id)
                ->get()
                ->map(fn (SecurityKey $key) => Arr::only($key->toArray(), ['name', 'created_at', 'last_used_at']))
                ->all();

            return ["2fa/{$this->user->id}.json" => $this->encodeForExport($this->sanitize($record) + ['security_keys' => $keys])];
        }

        return [];
    }

    protected function sanitize(TwoFactor $twoFactor): array
    {
        // Anyone with the user's session can request an export, and the secrets
        // and backup code hashes would let them make or crack a code.
        return Arr::only($twoFactor->toArray(), ['is_active', 'created_at', 'updated_at']);
    }

    public static function anonymizeDescription(): string
    {
        return self::deleteDescription();
    }

    public function anonymize(): void
    {
        $this->delete();
    }

    public function delete(): void
    {
        SecurityKey::query()
            ->where('user_id', $this->user->id)
            ->delete();

        TwoFactor::query()
            ->where('user_id', $this->user->id)
            ->delete();
    }
}
