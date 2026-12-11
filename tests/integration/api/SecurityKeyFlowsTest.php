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

use Carbon\Carbon;
use Flarum\Extend;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\PasswordToken;
use Flarum\User\User;
use IanM\TwoFactor\Model\SecurityKey;
use IanM\TwoFactor\Model\TwoFactor;
use IanM\TwoFactor\Tests\integration\GeneratesTwoFactorCodes;
use IanM\TwoFactor\Tests\integration\ReloadsNotifiedUsers;
use IanM\TwoFactor\Tests\integration\SoftwareAuthenticator;
use IanM\TwoFactor\Tests\integration\UsesSecurityKeys;
use Illuminate\Contracts\Cache\Repository;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class SecurityKeyFlowsTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use GeneratesTwoFactorCodes;
    use ReloadsNotifiedUsers;
    use UsesSecurityKeys;

    protected SoftwareAuthenticator $key;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extend(
            (new Extend\Csrf())
                ->exemptRoute('savePassword')
                ->exemptRoute('user.twofactor.security-keys.assertion-options')
                ->exemptRoute('user.twofactor.security-keys.options')
        );

        $this->extension('ianm-twofactor');

        $this->key = new SoftwareAuthenticator();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'nokeys', 'email' => 'nokeys@machine.local', 'is_email_confirmed' => 1, 'password' => $this->normalUser()['password']],
            ],
            TwoFactor::class => [$this->twoFactorRow(2), $this->twoFactorRow(3)],
            SecurityKey::class => [$this->securityKeyRow($this->key, 2, 1)],
            PasswordToken::class => [
                ['token' => 'resettoken', 'user_id' => 2, 'created_at' => Carbon::now()],
                ['token' => 'nokeystoken', 'user_id' => 3, 'created_at' => Carbon::now()],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        $this->app()->getContainer()->make(Repository::class)->clear();

        parent::tearDown();
    }

    #[Test]
    public function a_signed_in_user_can_get_a_challenge_for_their_keys()
    {
        $options = $this->sessionChallenge(2);

        $this->assertEquals([SoftwareAuthenticator::base64url($this->key->credentialId)], array_column($options['allowCredentials'], 'id'));
    }

    #[Test]
    public function a_user_without_keys_gets_no_challenge()
    {
        $response = $this->send($this->request('POST', '/api/users/twofactor/security-keys/assertion-options', ['authenticatedAs' => 3]));

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertNull(json_decode((string) $response->getBody(), true)['publicKey']);
    }

    #[Test]
    public function guests_get_no_challenge()
    {
        $response = $this->send($this->request('POST', '/api/users/twofactor/security-keys/assertion-options'));

        $this->assertEquals(401, $response->getStatusCode());
    }

    #[Test]
    public function a_key_can_turn_2fa_off()
    {
        $response = $this->send($this->request('DELETE', '/api/users/2/twofactor/disable', [
            'authenticatedAs' => 2,
            'json' => ['token' => $this->key->get($this->sessionChallenge(2))],
        ]));

        $this->assertEquals(204, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNull(TwoFactor::query()->where('user_id', 2)->first());
    }

    #[Test]
    public function a_key_can_verify_the_current_device_before_a_change()
    {
        $response = $this->send($this->request('POST', '/api/users/twofactor/verify-current', [
            'authenticatedAs' => 2,
            'json' => ['token' => $this->key->get($this->sessionChallenge(2))],
        ]));

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNotEmpty(json_decode((string) $response->getBody(), true)['changeToken']);
    }

    #[Test]
    public function a_key_can_allow_adding_another_key()
    {
        $options = json_decode((string) $this->send($this->request('POST', '/api/users/twofactor/security-keys/options', [
            'authenticatedAs' => 2,
            'json' => ['token' => $this->key->get($this->sessionChallenge(2))],
        ]))->getBody(), true)['publicKey'];

        $response = $this->send($this->request('POST', '/api/users/twofactor/security-keys', [
            'authenticatedAs' => 2,
            'json' => ['name' => 'Spare', 'credential' => (new SoftwareAuthenticator())->create($options)],
        ]));

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals(2, $this->securityKeyCount(2));
    }

    #[Test]
    public function the_password_reset_page_offers_the_users_keys()
    {
        $page = (string) $this->send($this->request('GET', '/reset/resettoken'))->getBody();

        $this->assertEquals('localhost', $this->embeddedOptions($page)['rpId']);
    }

    #[Test]
    public function the_password_reset_page_offers_nothing_without_keys()
    {
        $page = (string) $this->send($this->request('GET', '/reset/nokeystoken'))->getBody();

        $this->assertNull($this->embeddedOptions($page));
        $this->assertStringNotContainsString('TwoFactor-securityKey', $page);
    }

    #[Test]
    public function a_key_can_confirm_a_password_reset()
    {
        $page = (string) $this->send($this->request('GET', '/reset/resettoken'))->getBody();

        $response = $this->send(
            (new ServerRequest(['REMOTE_ADDR' => '127.0.0.1'], [], '/reset', 'POST'))
                ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
                ->withParsedBody([
                    'passwordToken' => 'resettoken',
                    'password' => 'new-password-123',
                    'password_confirmation' => 'new-password-123',
                    'twoFactorToken' => $this->key->get($this->embeddedOptions($page)),
                ])
        );

        $this->assertEquals(302, $response->getStatusCode());
        $this->assertStringNotContainsString('/reset/', $response->getHeaderLine('Location'));
        $this->assertTrue(User::find(2)->checkPassword('new-password-123'));
    }

    /**
     * @return array<string, mixed>
     */
    protected function sessionChallenge(int $userId): array
    {
        $response = $this->send($this->request('POST', '/api/users/twofactor/security-keys/assertion-options', ['authenticatedAs' => $userId]));

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        return json_decode((string) $response->getBody(), true)['publicKey'];
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function embeddedOptions(string $page): ?array
    {
        if (! preg_match('/data-security-key-options="([^"]*)"/', $page, $matches)) {
            return null;
        }

        return json_decode(html_entity_decode($matches[1], ENT_QUOTES), true)['publicKey'];
    }
}
