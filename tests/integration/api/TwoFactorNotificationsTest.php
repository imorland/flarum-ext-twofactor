<?php

/*
 * This file is part of ianm/twofactor.
 *
 * Copyright (c) 2023 IanM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace IanM\TwoFactor\Tests\integration\api;

use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use IanM\TwoFactor\Event\Disabled;
use IanM\TwoFactor\Event\SecurityKeyAdded;
use IanM\TwoFactor\Event\SecurityKeyRemoved;
use IanM\TwoFactor\Job\SendNotifications;
use IanM\TwoFactor\Model\TwoFactor;
use IanM\TwoFactor\Tests\integration\GeneratesTwoFactorCodes;
use IanM\TwoFactor\Tests\integration\ReloadsNotifiedUsers;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Queue\SerializesModels;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use ReflectionNamedType;
use ReflectionParameter;

class TwoFactorNotificationsTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use GeneratesTwoFactorCodes;
    use ReloadsNotifiedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('ianm-twofactor');

        $this->prepareDatabase([
            User::class => [$this->normalUser()],
            TwoFactor::class => [$this->twoFactorRow(2)],
        ]);
    }

    protected function tearDown(): void
    {
        $this->app()->getContainer()->make(Repository::class)->clear();

        parent::tearDown();
    }

    /**
     * Every event the notification job takes, so one added later is covered too.
     */
    public static function events(): array
    {
        $type = (new ReflectionParameter([SendNotifications::class, '__construct'], 'event'))->getType();

        return array_combine(
            array_map(fn (ReflectionNamedType $type) => $type->getName(), $type->getTypes()),
            array_map(fn (ReflectionNamedType $type) => [$type->getName()], $type->getTypes()),
        );
    }

    #[Test]
    #[DataProvider('events')]
    public function a_queued_notification_carries_no_2fa_details(string $eventClass)
    {
        $this->app();
        $user = User::query()->with('twoFactor')->find(2);
        $hashes = json_decode($user->twoFactor->backup_codes = json_encode([password_hash('246810', PASSWORD_BCRYPT)]), true);

        $this->assertContains(SerializesModels::class, class_uses_recursive($eventClass), 'The event serializes its models as identifiers');

        $event = match ($eventClass) {
            Disabled::class => new Disabled($user, $user),
            SecurityKeyAdded::class, SecurityKeyRemoved::class => new $eventClass($user, 'Desk key'),
            default => new $eventClass($user),
        };

        $payload = serialize(new SendNotifications($event));

        $this->assertStringNotContainsString($this->secret, $payload);
        $this->assertStringNotContainsString($hashes[0], $payload);
        $this->assertStringNotContainsString($user->password, $payload);
        $this->assertNotNull($user->twoFactor, 'The caller\'s model is left as it was');

        $restored = unserialize($payload);
        $this->assertEquals(2, $restored->event->user->id);
        $this->assertFalse($restored->event->user->relationLoaded('twoFactor'), 'Core\'s notification jobs get the user without its 2FA record');
    }

    #[Test]
    public function the_status_changed_email_greets_the_recipient_once()
    {
        $mail = new TestHandler();
        $this->app()->getContainer()->make(LoggerInterface::class)->pushHandler($mail);

        $response = $this->send($this->request('DELETE', '/api/users/2/twofactor/disable', [
            'authenticatedAs' => 2,
            'json' => ['token' => $this->correctCode()],
        ]));

        $this->assertEquals(204, $response->getStatusCode());

        $sent = implode("\n", array_map(fn ($record) => $record->message, $mail->getRecords()));

        $this->assertStringContainsString('Two-Factor Authentication has been disabled for your account', $sent);
        $this->assertStringNotContainsString('Hello normal', $sent, 'Core\'s layout already greets the recipient');
    }
}
