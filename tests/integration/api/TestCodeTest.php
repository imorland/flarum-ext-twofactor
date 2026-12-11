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
use IanM\TwoFactor\Model\TwoFactor;
use IanM\TwoFactor\Tests\integration\GeneratesTwoFactorCodes;
use Illuminate\Contracts\Cache\Repository;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class TestCodeTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use GeneratesTwoFactorCodes;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('ianm-twofactor');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'fresh', 'email' => 'fresh@machine.local', 'is_email_confirmed' => 1],
            ],
            TwoFactor::class => [$this->twoFactorRow(2)],
        ]);
    }

    protected function tearDown(): void
    {
        $this->app()->getContainer()->make(Repository::class)->clear();

        parent::tearDown();
    }

    #[Test]
    public function a_code_from_the_app_passes_without_changing_anything()
    {
        $this->app();
        $before = TwoFactor::query()->where('user_id', 2)->first()->getAttributes();

        $response = $this->testCode($this->correctCode(), 2);

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([], json_decode((string) $response->getBody(), true)['backupCodes']);
        $this->assertEquals($before, TwoFactor::query()->where('user_id', 2)->first()->getAttributes());
    }

    #[Test]
    public function a_wrong_code_fails()
    {
        $this->assertEquals(422, $this->testCode($this->wrongCode(), 2)->getStatusCode());
    }

    #[Test]
    public function a_backup_code_fails_and_is_not_used_up()
    {
        $this->app();
        $backupCode = $this->wrongCode();
        $codes = json_encode([password_hash($backupCode, PASSWORD_BCRYPT)]);
        TwoFactor::query()->where('user_id', 2)->update(['backup_codes' => $codes]);

        $this->assertEquals(422, $this->testCode($backupCode, 2)->getStatusCode());
        $this->assertSame($codes, TwoFactor::query()->where('user_id', 2)->value('backup_codes'));
    }

    #[Test]
    public function a_code_cannot_be_tested_before_2fa_is_on()
    {
        $this->app();
        TwoFactor::query()->insert(['is_active' => false] + $this->twoFactorRow(3));

        $this->assertEquals(422, $this->testCode($this->correctCode(), 3)->getStatusCode());
        $this->assertEquals(0, TwoFactor::query()->where('user_id', 3)->value('is_active'));
    }

    protected function testCode(string $code, int $userId): ResponseInterface
    {
        return $this->send($this->request('POST', '/api/users/twofactor/verify', [
            'authenticatedAs' => $userId,
            'json' => ['token' => $code, 'reVerify' => true],
        ]));
    }
}
