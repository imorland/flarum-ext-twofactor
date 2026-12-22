<?php

/*
 * This file is part of ianm/twofactor.
 *
 * Copyright (c) 2023 IanM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace IanM\TwoFactor\tests\integration\api;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use IanM\TwoFactor\Model\TwoFactor;
use IanM\TwoFactor\Tests\integration\GeneratesTwoFactorCodes;
use IanM\TwoFactor\Tests\integration\ReloadsNotifiedUsers;
use Illuminate\Contracts\Cache\Repository;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\Test;

class DisableTwoFactorTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use GeneratesTwoFactorCodes;
    use ReloadsNotifiedUsers;

    private const SECRET = 'OIZ2R42HL2ZNUJNJU72P4EK26CQSD5JLEC7AVH7BCBJKRCUBUPLHXQ4TCAYVFZPDAGH3QDPHWABLMT36QAKTIFPNL5NKTR2BGVIY3GY';

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('ianm-twofactor');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'guarded', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'guarded@machine.local', 'is_email_confirmed' => 1],
                ['id' => 5, 'username' => 'admin2', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'admin2@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'manager', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'manager@machine.local', 'is_email_confirmed' => 1],
            ],
            Group::class => [
                ['id' => 100, 'name_singular' => 'Guardian', 'name_plural' => 'Guardians', 'tfa_required' => true],
                ['id' => 101, 'name_singular' => 'Manager', 'name_plural' => 'Managers'],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => 100],
                ['user_id' => 4, 'group_id' => 101],
                ['user_id' => 5, 'group_id' => Group::ADMINISTRATOR_ID],
            ],
            'group_permission' => [
                ['group_id' => 101, 'permission' => 'ianm-twofactor.manageOthers'],
            ],
            TwoFactor::class => [
                ['id' => 1, 'user_id' => 2, 'secret' => self::SECRET, 'backup_codes' => '[]', 'is_active' => true, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()],
                ['id' => 3, 'user_id' => 1, 'secret' => self::SECRET, 'backup_codes' => '[]', 'is_active' => true, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()],
                ['id' => 2, 'user_id' => 3, 'secret' => self::SECRET, 'backup_codes' => '[]', 'is_active' => true, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        $this->app()->getContainer()->make(Repository::class)->clear();

        parent::tearDown();
    }

    #[Test]
    public function user_can_disable_their_own_2fa_with_a_current_code()
    {
        $response = $this->disable(2, 2, TOTP::createFromSecret(self::SECRET)->now());

        $this->assertEquals(204, $response->getStatusCode());
        $this->assertFalse($this->twoFactorActive(2));
    }

    #[Test]
    public function user_cannot_disable_their_own_2fa_without_a_current_code()
    {
        $this->assertEquals(422, $this->disable(2, 2)->getStatusCode());
        $this->assertEquals(422, $this->disable(2, 2, $this->wrongCode(self::SECRET))->getStatusCode());
        $this->assertTrue($this->twoFactorActive(2));
    }

    #[Test]
    public function wrong_codes_are_limited()
    {
        foreach (range(1, 5) as $attempt) {
            $this->assertEquals(422, $this->disable(2, 2, $this->wrongCode(self::SECRET))->getStatusCode(), "Attempt $attempt");
        }

        $this->assertEquals(429, $this->disable(2, 2, TOTP::createFromSecret(self::SECRET)->now())->getStatusCode());
        $this->assertTrue($this->twoFactorActive(2));
    }

    #[Test]
    public function user_in_a_group_requiring_2fa_cannot_disable_their_own_2fa()
    {
        $response = $this->disable(3, 3);

        $this->assertEquals(403, $response->getStatusCode());
        $this->assertTrue($this->twoFactorActive(3));
    }

    #[Test]
    public function user_cannot_disable_another_users_2fa_without_permission()
    {
        $response = $this->disable(2, 3);

        $this->assertEquals(403, $response->getStatusCode());
        $this->assertTrue($this->twoFactorActive(3));
    }

    #[Test]
    public function admin_can_disable_another_users_2fa_although_their_own_group_requires_it()
    {
        $response = $this->disable(1, 2);

        $this->assertEquals(204, $response->getStatusCode());
        $this->assertFalse($this->twoFactorActive(2));
    }

    #[Test]
    public function admin_can_disable_2fa_for_a_user_whose_group_requires_it()
    {
        $response = $this->disable(1, 3);

        $this->assertEquals(204, $response->getStatusCode());
        $this->assertFalse($this->twoFactorActive(3));
    }

    #[Test]
    public function disabling_2fa_for_an_unknown_user_returns_404()
    {
        $response = $this->disable(1, 999);

        $this->assertEquals(404, $response->getStatusCode());
    }

    #[Test]
    public function can_disable_attribute_is_false_for_a_user_whose_own_group_requires_2fa()
    {
        $this->assertFalse($this->canDisableAttribute(3, 3));
    }

    #[Test]
    public function can_disable_attribute_is_true_for_an_admin_viewing_a_user_whose_group_requires_2fa()
    {
        $this->assertTrue($this->canDisableAttribute(1, 3));
    }

    #[Test]
    public function user_who_manages_others_sees_whether_2fa_is_on_and_can_disable_it()
    {
        $attributes = $this->userAttributes(4, 2);

        $this->assertTrue($attributes['twoFactorEnabled']);
        $this->assertTrue($attributes['canDisable2FA']);
        $this->assertArrayNotHasKey('backupCodesRemaining', $attributes);

        $this->assertEquals(204, $this->disable(4, 2)->getStatusCode());
        $this->assertFalse($this->userAttributes(4, 2)['twoFactorEnabled']);
    }

    #[Test]
    public function user_who_manages_others_cannot_disable_an_admins_2fa()
    {
        $this->assertFalse($this->canDisableAttribute(4, 1));
        $this->assertEquals(403, $this->disable(4, 1)->getStatusCode());
        $this->assertTrue($this->twoFactorActive(1));
    }

    #[Test]
    public function admin_can_disable_another_admins_2fa()
    {
        $this->assertTrue($this->canDisableAttribute(5, 1));
        $this->assertEquals(204, $this->disable(5, 1)->getStatusCode());
        $this->assertFalse($this->twoFactorActive(1));
    }

    #[Test]
    public function users_embedded_in_other_resources_do_not_each_load_their_groups()
    {
        $ids = range(10, 16);

        $this->prepareDatabase([
            User::class => array_map(fn (int $id) => ['id' => $id, 'username' => "editor$id", 'email' => "editor$id@machine.local", 'is_email_confirmed' => 1], $ids),
            Discussion::class => [
                ['id' => 1, 'title' => 'Edited', 'user_id' => 2, 'first_post_id' => 10, 'comment_count' => count($ids), 'created_at' => Carbon::now()],
            ],
            Post::class => array_map(fn (int $id) => ['id' => $id, 'number' => $id - 9, 'discussion_id' => 1, 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>Text</p></t>', 'created_at' => Carbon::now(), 'edited_at' => Carbon::now(), 'edited_user_id' => $id], $ids),
        ]);

        $response = $this->send(
            $this->request('GET', '/api/posts', ['authenticatedAs' => 4])->withQueryParams(['filter' => ['discussion' => '1'], 'include' => 'editedUser', 'fields' => ['users' => 'username,canDisable2FA']])
        );

        $this->assertEquals(200, $response->getStatusCode());

        $included = json_decode((string) $response->getBody(), true)['included'];
        $editors = array_filter($included, fn (array $resource) => $resource['type'] === 'users' && in_array((int) $resource['id'], $ids));

        // The test case itself fails a request that runs a query per user.
        $this->assertCount(count($ids), $editors);
    }

    private function disable(int $actorId, int $userId, ?string $code = null)
    {
        return $this->send(
            $this->request('DELETE', "/api/users/$userId/twofactor/disable", array_filter([
                'authenticatedAs' => $actorId,
                'json' => $code === null ? null : ['token' => $code],
            ]))
        );
    }

    private function canDisableAttribute(int $actorId, int $userId): bool
    {
        return $this->userAttributes($actorId, $userId)['canDisable2FA'];
    }

    private function userAttributes(int $actorId, int $userId): array
    {
        $response = $this->send(
            $this->request('GET', "/api/users/$userId", ['authenticatedAs' => $actorId])
        );

        $this->assertEquals(200, $response->getStatusCode());

        return json_decode((string) $response->getBody(), true)['data']['attributes'];
    }

    private function twoFactorActive(int $userId): bool
    {
        return TwoFactor::query()->where('user_id', $userId)->where('is_active', true)->exists();
    }
}
