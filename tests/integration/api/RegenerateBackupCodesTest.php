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
use IanM\TwoFactor\Event\BackupCodesRegenerated;
use IanM\TwoFactor\Job\SendNotifications;
use IanM\TwoFactor\Model\TwoFactor;
use IanM\TwoFactor\Tests\integration\GeneratesTwoFactorCodes;
use IanM\TwoFactor\Tests\integration\ReloadsNotifiedUsers;
use Illuminate\Contracts\Cache\Repository;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

class RegenerateBackupCodesTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use GeneratesTwoFactorCodes;
    use ReloadsNotifiedUsers;

    private const OLD_CODE = '246810';

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('ianm-twofactor');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'nofactor', 'email' => 'nofactor@machine.local', 'is_email_confirmed' => 1],
            ],
            TwoFactor::class => [
                array_merge($this->twoFactorRow(2), ['backup_codes' => json_encode([password_hash(self::OLD_CODE, PASSWORD_BCRYPT)])]),
            ],
        ]);
    }

    protected function tearDown(): void
    {
        $this->app()->getContainer()->make(Repository::class)->clear();

        parent::tearDown();
    }

    #[Test]
    public function a_current_code_replaces_every_backup_code_with_a_new_set()
    {
        $response = $this->regenerate(2, $this->correctCode());

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $codes = json_decode((string) $response->getBody(), true)['backupCodes'];
        $this->assertCount(5, $codes);

        $stored = json_decode(TwoFactor::query()->where('user_id', 2)->value('backup_codes'), true);
        $this->assertCount(5, $stored);

        foreach ($codes as $index => $code) {
            $this->assertTrue(password_verify((string) $code, $stored[$index]));
        }

        foreach ($stored as $hash) {
            $this->assertFalse(password_verify(self::OLD_CODE, $hash));
        }
    }

    #[Test]
    public function the_user_is_emailed_without_the_codes()
    {
        $mail = new TestHandler();
        $this->app()->getContainer()->make(LoggerInterface::class)->pushHandler($mail);

        $codes = json_decode((string) $this->regenerate(2, $this->correctCode())->getBody(), true)['backupCodes'];

        $sent = implode("\n", array_map(fn ($record) => $record->message, $mail->getRecords()));

        $this->assertStringContainsString('To: normal <normal@machine.local>', $sent);
        $this->assertStringContainsString('Subject: New Two-Factor Authentication backup codes for your account', $sent);
        $this->assertStringContainsString('Your previous backup codes no longer work.', $sent);
        $this->assertStringNotContainsString('Hello normal', $sent, 'Core\'s layout already greets the recipient');

        foreach ($codes as $code) {
            $this->assertStringNotContainsString((string) $code, $sent);
        }
    }

    #[Test]
    public function the_queued_notification_does_not_carry_the_2fa_secret()
    {
        $this->app();
        $user = User::query()->with('twoFactor')->find(2);

        $payload = serialize(new SendNotifications(new BackupCodesRegenerated($user)));

        $this->assertStringNotContainsString($this->secret, $payload);
        $this->assertNotNull($user->twoFactor, 'The event leaves the caller\'s model as it was');
    }

    #[Test]
    public function a_backup_code_cannot_be_used_to_regenerate_backup_codes()
    {
        $response = $this->regenerate(2, self::OLD_CODE);

        $this->assertEquals(422, $response->getStatusCode());
        $this->assertStringContainsString("backup codes can't be used here", json_decode((string) $response->getBody(), true)['errors'][0]['detail']);
        $this->assertBackupCodesUnchanged();
    }

    #[Test]
    public function a_wrong_code_does_not_regenerate_backup_codes()
    {
        $response = $this->regenerate(2, $this->wrongCode());

        $this->assertEquals(422, $response->getStatusCode());
        $this->assertStringNotContainsString('backupCodes', (string) $response->getBody());
        $this->assertBackupCodesUnchanged();
    }

    #[Test]
    public function a_missing_code_does_not_regenerate_backup_codes()
    {
        $response = $this->regenerate(2, null);

        $this->assertEquals(422, $response->getStatusCode());
        $this->assertBackupCodesUnchanged();
    }

    #[Test]
    public function a_user_without_2fa_cannot_regenerate_backup_codes()
    {
        $response = $this->regenerate(3, '123456');

        $this->assertEquals(422, $response->getStatusCode());
        $this->assertNull(TwoFactor::query()->where('user_id', 3)->first());
    }

    protected function regenerate(int $userId, ?string $code): ResponseInterface
    {
        return $this->send($this->request('POST', '/api/users/twofactor/backup-codes', [
            'authenticatedAs' => $userId,
            'json' => array_filter(['token' => $code]),
        ]));
    }

    protected function assertBackupCodesUnchanged(): void
    {
        $stored = json_decode(TwoFactor::query()->where('user_id', 2)->value('backup_codes'), true);

        $this->assertCount(1, $stored);
        $this->assertTrue(password_verify(self::OLD_CODE, $stored[0]));
    }
}
