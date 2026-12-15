<?php

/*
 * This file is part of ianm/twofactor.
 *
 * Copyright (c) 2023 IanM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace IanM\TwoFactor\Notification;

use Carbon\Carbon;
use Flarum\Notification\AlertableInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\MailableInterface;
use Flarum\User\User;
use IanM\TwoFactor\Event\BackupCodesRegenerated;
use IanM\TwoFactor\Event\DeviceChanged;
use IanM\TwoFactor\Event\Disabled;
use IanM\TwoFactor\Event\Enabled;
use IanM\TwoFactor\Event\SecurityKeyAdded;
use IanM\TwoFactor\Event\SecurityKeyRemoved;

class TwoFactorStatusChangedBlueprint implements BlueprintInterface, MailableInterface, AlertableInterface
{
    public function __construct(public Enabled|Disabled|DeviceChanged|BackupCodesRegenerated|SecurityKeyAdded|SecurityKeyRemoved $event)
    {
    }

    public function getFromUser(): ?\Flarum\User\User
    {
        if ($this->event instanceof Disabled) {
            return $this->event->actor;
        }

        return $this->event->user;
    }

    public function getSubject(): ?\Flarum\Database\AbstractModel
    {
        return $this->event->user;
    }

    public static function getType(): string
    {
        return '2faStatusChanged';
    }

    public function type(): string
    {
        return match (true) {
            $this->event instanceof Enabled => 'enabled',
            $this->event instanceof Disabled => 'disabled',
            $this->event instanceof DeviceChanged => 'device_changed',
            $this->event instanceof BackupCodesRegenerated => 'backup_codes_regenerated',
            $this->event instanceof SecurityKeyAdded => 'security_key_added',
            $this->event instanceof SecurityKeyRemoved => 'security_key_removed',
        };
    }

    public static function getSubjectModel(): string
    {
        return User::class;
    }

    public function getData(): mixed
    {
        return array_filter([
            'generated' => Carbon::now()->toIso8601String(),
            'keyName' => $this->keyName(),
        ]);
    }

    public function keyName(): ?string
    {
        return $this->event instanceof SecurityKeyAdded || $this->event instanceof SecurityKeyRemoved ? $this->event->keyName : null;
    }

    public function getEmailViews(): array
    {
        return [
            'text' => 'ianm-two-factor::email.plain.status_changed', 'html' => 'ianm-two-factor::email.html.status_changed'
        ];
    }

    public function getEmailSubject(\Flarum\Locale\TranslatorInterface $translator): string
    {
        if ($this->hasOwnWording()) {
            return $translator->trans('ianm-twofactor.email.subject.'.$this->type());
        }

        return $translator->trans('ianm-twofactor.email.subject.status_changed', [
            '{type}' => $translator->trans('ianm-twofactor.email.status_type.'.$this->type()),
        ]);
    }

    public function emailBodyKey(): string
    {
        return 'ianm-twofactor.email.body.'.($this->hasOwnWording() ? $this->type() : 'status_changed');
    }

    /**
     * New backup codes and key changes don't change whether 2FA is on, so they don't fit "2FA has been {type}".
     */
    private function hasOwnWording(): bool
    {
        return $this->event instanceof BackupCodesRegenerated
            || $this->event instanceof SecurityKeyAdded
            || $this->event instanceof SecurityKeyRemoved;
    }
}
