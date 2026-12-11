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

use Flarum\Extend;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use IanM\TwoFactor\Model\SecurityKey;
use IanM\TwoFactor\Model\TwoFactor;
use IanM\TwoFactor\Services\SecurityKeys;
use IanM\TwoFactor\Tests\integration\GeneratesTwoFactorCodes;
use IanM\TwoFactor\Tests\integration\ReloadsNotifiedUsers;
use IanM\TwoFactor\Tests\integration\SoftwareAuthenticator;
use IanM\TwoFactor\Tests\integration\UsesSecurityKeys;
use Illuminate\Contracts\Cache\Repository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class SecurityKeyRegistrationTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use GeneratesTwoFactorCodes;
    use ReloadsNotifiedUsers;
    use UsesSecurityKeys;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extend((new Extend\Csrf())->exemptRoute('user.twofactor.security-keys.options'));

        $this->extension('ianm-twofactor');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'nofactor', 'email' => 'nofactor@machine.local', 'is_email_confirmed' => 1],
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
    public function options_describe_this_forum_and_user()
    {
        $options = $this->registrationOptions(2);

        $this->assertEquals('localhost', $options['rp']['id']);
        $this->assertEquals('normal', $options['user']['name']);
        $this->assertNotEmpty($options['challenge']);
        $this->assertEquals('none', $options['attestation']);
        $this->assertSame([], $options['excludeCredentials']);
    }

    #[Test]
    public function a_key_can_be_added_after_a_current_code()
    {
        $key = new SoftwareAuthenticator();

        $response = $this->register(2, 'YubiKey', $key->create($this->registrationOptions(2)));

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());

        $data = json_decode((string) $response->getBody(), true);
        $this->assertEquals('YubiKey', $data['name']);

        $stored = SecurityKey::query()->where('user_id', 2)->sole();
        $this->assertEquals('YubiKey', $stored->name);
        $this->assertEquals(SoftwareAuthenticator::base64url($key->credentialId), $stored->credential_id);
        $this->assertStringContainsString('BEGIN PUBLIC KEY', $stored->public_key);
        $this->assertEquals(TwoFactor::query()->where('user_id', 2)->value('id'), $stored->two_factor_id);
    }

    #[Test]
    public function keys_already_added_are_excluded_from_new_options()
    {
        $key = new SoftwareAuthenticator();
        $this->register(2, 'First', $key->create($this->registrationOptions(2)));

        $options = $this->registrationOptions(2);

        $this->assertEquals([SoftwareAuthenticator::base64url($key->credentialId)], array_column($options['excludeCredentials'], 'id'));
    }

    #[Test]
    public function the_key_prompt_needs_a_current_code_first()
    {
        $this->assertEquals(422, $this->options(2, '')->getStatusCode());
        $this->assertEquals(422, $this->options(2, $this->wrongCode())->getStatusCode());
    }

    #[Test]
    public function wrong_codes_for_the_key_prompt_are_limited()
    {
        foreach (range(1, 5) as $attempt) {
            $this->assertEquals(422, $this->options(2, $this->wrongCode())->getStatusCode(), "Attempt $attempt");
        }

        $this->assertEquals(429, $this->options(2, $this->correctCode())->getStatusCode());
    }

    #[Test]
    public function a_key_needs_a_name()
    {
        $key = new SoftwareAuthenticator();

        $response = $this->register(2, '  ', $key->create($this->registrationOptions(2)));

        $this->assertEquals(422, $response->getStatusCode());
        $this->assertEquals(0, $this->securityKeyCount(2));
    }

    #[Test]
    public function a_challenge_can_only_be_used_once()
    {
        $options = $this->registrationOptions(2);

        $this->assertEquals(201, $this->register(2, 'One', (new SoftwareAuthenticator())->create($options))->getStatusCode());
        $this->assertEquals(422, $this->register(2, 'Two', (new SoftwareAuthenticator())->create($options))->getStatusCode());
        $this->assertEquals(1, $this->securityKeyCount(2));
    }

    #[Test]
    public function a_challenge_the_server_did_not_issue_is_refused()
    {
        $options = ['challenge' => SoftwareAuthenticator::base64url(random_bytes(32))];

        $this->assertEquals(422, $this->register(2, 'Key', (new SoftwareAuthenticator())->create($options))->getStatusCode());
        $this->assertEquals(0, $this->securityKeyCount(2));
    }

    #[Test]
    public function another_users_challenge_is_refused()
    {
        $this->prepareDatabase([TwoFactor::class => [$this->twoFactorRow(3)]]);

        $otherUsersOptions = $this->registrationOptions(3);

        $this->assertEquals(422, $this->register(2, 'Key', (new SoftwareAuthenticator())->create($otherUsersOptions))->getStatusCode());
        $this->assertEquals(0, $this->securityKeyCount(2));
    }

    #[Test]
    public function a_challenge_from_before_2fa_was_turned_off_and_on_again_is_refused()
    {
        $options = $this->registrationOptions(2);

        TwoFactor::query()->where('user_id', 2)->first()->delete();
        TwoFactor::unguarded(fn () => TwoFactor::query()->insert($this->twoFactorRow(2, 7)));
        $this->assertTrue(TwoFactor::query()->whereKey(7)->value('is_active'));

        $this->assertEquals(422, $this->register(2, 'Key', (new SoftwareAuthenticator())->create($options))->getStatusCode());
        $this->assertEquals(0, $this->securityKeyCount(2));
    }

    #[Test]
    public function a_challenge_from_before_the_authentication_app_was_changed_is_refused()
    {
        $options = $this->registrationOptions(2);

        $twoFactor = TwoFactor::query()->where('user_id', 2)->first();
        $twoFactor->temp_secret = 'JBSWY3DPEHPK3PXQ';
        $twoFactor->commitTempSecret();

        $this->assertEquals(422, $this->register(2, 'Key', (new SoftwareAuthenticator())->create($options))->getStatusCode());
        $this->assertEquals(0, $this->securityKeyCount(2));
    }

    #[Test]
    public function a_response_made_for_another_site_is_refused()
    {
        $options = $this->registrationOptions(2);

        $wrongOrigin = (new SoftwareAuthenticator())->create($options, 'http://localhost.evil.example');
        $this->assertEquals(422, $this->register(2, 'Key', $wrongOrigin)->getStatusCode());

        $wrongRp = (new SoftwareAuthenticator('evil.example'))->create($this->registrationOptions(2));
        $this->assertEquals(422, $this->register(2, 'Key', $wrongRp)->getStatusCode());

        $this->assertEquals(0, $this->securityKeyCount(2));
    }

    #[Test]
    public function malformed_credentials_are_refused()
    {
        $this->registrationOptions(2);

        $this->assertEquals(422, $this->register(2, 'Key', ['clientDataJSON' => 'not-json', 'attestationObject' => '!!'])->getStatusCode());
        $this->assertEquals(422, $this->register(2, 'Key', null)->getStatusCode());
    }

    public static function malformedAttestations(): array
    {
        $fmtNone = "\x63fmt\x64none\x67attStmt\xa0";

        return [
            'authData is a number' => ["\xa3".$fmtNone."\x68authData\x05"],
            'authData is too short' => ["\xa3".$fmtNone."\x68authData\x4a0123456789"],
            'no authData' => ["\xa2".$fmtNone],
            'not a map' => ["\x05"],
            'truncated' => ["\xa3\x63fm"],
        ];
    }

    #[Test]
    #[DataProvider('malformedAttestations')]
    public function malformed_attestations_for_a_real_challenge_are_refused(string $attestationObject)
    {
        $credential = (new SoftwareAuthenticator())->create($this->registrationOptions(2));
        $credential['attestationObject'] = SoftwareAuthenticator::base64url($attestationObject);

        $response = $this->register(2, 'Key', $credential);

        $this->assertEquals(422, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals(0, $this->securityKeyCount(2));
    }

    public static function malformedPublicKeys(): array
    {
        return [
            'a number' => ["\x05"],
            'a map with a map for its type' => ["\xa1\x01\xa0"],
            'EC2 with numbers for its coordinates' => ["\xa5\x01\x02\x03\x26\x20\x01\x21\x05\x22\x05"],
            'EC2 without coordinates' => ["\xa3\x01\x02\x03\x26\x20\x01"],
            'an array' => ["\x82\x01\x02"],
        ];
    }

    #[Test]
    #[DataProvider('malformedPublicKeys')]
    public function malformed_public_keys_for_a_real_challenge_are_refused(string $coseKey)
    {
        $credential = (new SoftwareAuthenticator())->create($this->registrationOptions(2));
        $credential['attestationObject'] = SoftwareAuthenticator::base64url(self::attestationWithPublicKey($coseKey));

        $response = $this->register(2, 'Key', $credential);

        $this->assertEquals(422, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals(0, $this->securityKeyCount(2));
    }

    #[Test]
    public function the_same_key_cannot_be_added_twice()
    {
        $key = new SoftwareAuthenticator();

        $this->assertEquals(201, $this->register(2, 'One', $key->create($this->registrationOptions(2)))->getStatusCode());
        $this->assertEquals(422, $this->register(2, 'Again', $key->create($this->registrationOptions(2)))->getStatusCode());
        $this->assertEquals(1, $this->securityKeyCount(2));
    }

    #[Test]
    public function the_number_of_keys_is_limited()
    {
        $rows = [];

        foreach (range(1, SecurityKeys::MAX_KEYS) as $id) {
            $rows[] = $this->securityKeyRow(new SoftwareAuthenticator(), 2, $id);
        }

        $this->prepareDatabase([SecurityKey::class => $rows]);

        $this->assertEquals(422, $this->options(2, $this->correctCode())->getStatusCode());
    }

    #[Test]
    public function keys_need_2fa_to_be_enabled_first()
    {
        $this->assertEquals(422, $this->options(3, '123456')->getStatusCode());
    }

    #[Test]
    public function guests_cannot_add_keys()
    {
        $response = $this->send($this->request('POST', '/api/users/twofactor/security-keys/options'));

        $this->assertEquals(401, $response->getStatusCode());
    }

    #[Test]
    public function the_user_sees_their_own_keys()
    {
        $key = new SoftwareAuthenticator();
        $this->prepareDatabase([SecurityKey::class => [$this->securityKeyRow($key, 2, 1, 'Desk key')]]);

        $own = $this->userAttributes(2, 2);
        $this->assertCount(1, $own['twoFactorSecurityKeys']);
        $this->assertEquals(1, $own['twoFactorSecurityKeys'][0]['id']);
        $this->assertEquals('Desk key', $own['twoFactorSecurityKeys'][0]['name']);
        $this->assertArrayHasKey('createdAt', $own['twoFactorSecurityKeys'][0]);
        $this->assertArrayHasKey('lastUsedAt', $own['twoFactorSecurityKeys'][0]);
        $this->assertArrayNotHasKey('publicKey', $own['twoFactorSecurityKeys'][0]);
        $this->assertArrayNotHasKey('credentialId', $own['twoFactorSecurityKeys'][0]);

        $asAdmin = $this->userAttributes(2, 1);
        $this->assertArrayNotHasKey('twoFactorSecurityKeys', $asAdmin);
    }

    #[Test]
    public function the_key_list_is_only_sent_with_the_users_own_profile()
    {
        $key = new SoftwareAuthenticator();
        $this->register(2, 'Desk key', $key->create($this->registrationOptions(2)));

        $forum = json_decode((string) $this->send($this->request('GET', '/api', ['authenticatedAs' => 2]))->getBody(), true);
        $actor = collect($forum['included'])->first(fn ($resource) => $resource['type'] === 'users' && $resource['id'] === '2');

        $this->assertNotNull($actor);
        $this->assertArrayNotHasKey('twoFactorSecurityKeys', $actor['attributes'], 'Every page load would query the keys');
        $this->assertEquals(['Desk key'], array_column($this->userAttributes(2, 2)['twoFactorSecurityKeys'], 'name'));
    }

    #[Test]
    public function users_without_2fa_get_no_key_list()
    {
        $this->assertArrayNotHasKey('twoFactorSecurityKeys', $this->userAttributes(3, 3));
    }

    #[Test]
    public function the_user_can_remove_their_own_key()
    {
        $this->prepareDatabase([SecurityKey::class => [$this->securityKeyRow(new SoftwareAuthenticator(), 2, 1)]]);

        $response = $this->send($this->request('DELETE', '/api/users/twofactor/security-keys/1', ['authenticatedAs' => 2]));

        $this->assertEquals(204, $response->getStatusCode());
        $this->assertEquals(0, $this->securityKeyCount(2));
    }

    #[Test]
    public function nobody_else_can_remove_a_users_key()
    {
        $this->prepareDatabase([SecurityKey::class => [$this->securityKeyRow(new SoftwareAuthenticator(), 2, 1)]]);

        $this->assertEquals(404, $this->send($this->request('DELETE', '/api/users/twofactor/security-keys/1', ['authenticatedAs' => 3]))->getStatusCode());
        $this->assertEquals(404, $this->send($this->request('DELETE', '/api/users/twofactor/security-keys/1', ['authenticatedAs' => 1]))->getStatusCode());
        $this->assertEquals(1, $this->securityKeyCount(2));
    }

    #[Test]
    public function a_key_id_that_is_not_a_number_is_not_found()
    {
        $this->assertEquals(404, $this->send($this->request('DELETE', '/api/users/twofactor/security-keys/abc', ['authenticatedAs' => 2]))->getStatusCode());
        $this->assertEquals(404, $this->send($this->request('DELETE', '/api/users/twofactor/security-keys/99999999999999999999', ['authenticatedAs' => 2]))->getStatusCode());
    }

    #[Test]
    public function turning_2fa_off_removes_the_keys()
    {
        $this->prepareDatabase([SecurityKey::class => [$this->securityKeyRow(new SoftwareAuthenticator(), 2, 1)]]);

        $response = $this->send($this->request('DELETE', '/api/users/2/twofactor/disable', [
            'authenticatedAs' => 2,
            'json' => ['token' => $this->correctCode()],
        ]));

        $this->assertEquals(204, $response->getStatusCode());
        $this->assertEquals(0, $this->securityKeyCount(2));
    }

    #[Test]
    public function a_backup_code_cannot_open_the_key_prompt_and_is_not_spent()
    {
        $this->app();
        TwoFactor::query()->where('user_id', 2)->update(['backup_codes' => json_encode([password_hash('13579246', PASSWORD_BCRYPT)])]);

        $this->assertEquals(422, $this->options(2, '13579246')->getStatusCode());
        $this->assertCount(1, json_decode(TwoFactor::query()->where('user_id', 2)->value('backup_codes'), true));
    }

    #[Test]
    public function a_registered_key_can_open_the_key_prompt()
    {
        $key = new SoftwareAuthenticator();
        $this->assertEquals(201, $this->register(2, 'First', $key->create($this->registrationOptions(2)))->getStatusCode());

        $assertionOptions = $this->send($this->request('POST', '/api/users/twofactor/security-keys/assertion-options', ['authenticatedAs' => 2]));
        $publicKey = json_decode((string) $assertionOptions->getBody(), true)['publicKey'];

        $this->assertEquals(200, $this->options(2, $key->get($publicKey))->getStatusCode());
    }

    public static function unstorableNames(): array
    {
        return [
            'malformed UTF-8' => ["Key \xC3\x28"],
            'a NUL byte' => ["Key\0name"],
            'a control character' => ["Key\x07"],
        ];
    }

    #[Test]
    #[DataProvider('unstorableNames')]
    public function names_that_cannot_be_stored_or_shown_are_refused(string $name)
    {
        $credential = (new SoftwareAuthenticator())->create($this->registrationOptions(2));

        // Form-encoded, so the malformed name reaches the controller as it was sent.
        $response = $this->send($this->request('POST', '/api/users/twofactor/security-keys', ['authenticatedAs' => 2])
            ->withParsedBody(['name' => $name, 'credential' => $credential]));

        $this->assertEquals(422, $response->getStatusCode());
        $this->assertEquals(0, $this->securityKeyCount(2));
    }

    #[Test]
    public function the_user_handle_is_not_the_bare_user_id()
    {
        $first = $this->registrationOptions(2);
        $second = $this->registrationOptions(2);

        $this->assertNotEquals(SoftwareAuthenticator::base64url('2'), $first['user']['id']);
        $this->assertEquals($first['user']['id'], $second['user']['id'], 'The handle is stable for the account');
    }

    protected function options(int $userId, string $code): ResponseInterface
    {
        return $this->send($this->request('POST', '/api/users/twofactor/security-keys/options', [
            'authenticatedAs' => $userId,
            'json' => ['token' => $code],
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    protected function registrationOptions(int $userId): array
    {
        $response = $this->options($userId, $this->correctCode());

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        return json_decode((string) $response->getBody(), true)['publicKey'];
    }

    protected function register(int $userId, string $name, ?array $credential): ResponseInterface
    {
        return $this->send($this->request('POST', '/api/users/twofactor/security-keys', [
            'authenticatedAs' => $userId,
            'json' => ['name' => $name, 'credential' => $credential],
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    protected function userAttributes(int $userId, int $actorId): array
    {
        $response = $this->send($this->request('GET', "/api/users/$userId", ['authenticatedAs' => $actorId]));

        return json_decode((string) $response->getBody(), true)['data']['attributes'];
    }

    /**
     * An attestation whose authenticator data is well formed up to the credential's public key.
     */
    protected static function attestationWithPublicKey(string $coseKey): string
    {
        $credentialId = random_bytes(16);
        $authData = hash('sha256', 'localhost', true)."\x41".pack('N', 0).str_repeat("\0", 16).pack('n', strlen($credentialId)).$credentialId.$coseKey;

        return "\xa3\x63fmt\x64none\x67attStmt\xa0\x68authData\x59".pack('n', strlen($authData)).$authData;
    }
}
