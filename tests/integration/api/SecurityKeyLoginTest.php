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
use IanM\TwoFactor\Tests\integration\SoftwareAuthenticator;
use IanM\TwoFactor\Tests\integration\UsesSecurityKeys;
use Illuminate\Contracts\Cache\Repository;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class SecurityKeyLoginTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use GeneratesTwoFactorCodes;
    use UsesSecurityKeys;

    protected SoftwareAuthenticator $key;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extend((new Extend\Csrf)->exemptRoute('login'));

        $this->extension('ianm-twofactor');

        $this->key = new SoftwareAuthenticator();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'other', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'other@machine.local', 'is_email_confirmed' => 1],
            ],
            TwoFactor::class => [$this->twoFactorRow(2), $this->twoFactorRow(3)],
            SecurityKey::class => [$this->securityKeyRow($this->key, 2, 1)],
        ]);
    }

    protected function tearDown(): void
    {
        $this->app()->getContainer()->make(Repository::class)->clear();

        parent::tearDown();
    }

    #[Test]
    public function the_two_factor_required_error_offers_the_users_keys()
    {
        $options = $this->loginChallenge();

        $this->assertEquals('localhost', $options['rpId']);
        $this->assertEquals([SoftwareAuthenticator::base64url($this->key->credentialId)], array_column($options['allowCredentials'], 'id'));
    }

    #[Test]
    public function a_code_is_still_asked_for_when_no_key_challenge_can_be_issued()
    {
        $this->app();

        // Another request holds the user's challenge list for longer than a login waits.
        $lock = $this->app()->getContainer()->make(Repository::class)->getStore()->lock('twofactor-webauthn:assert:2:lock', 10);
        $this->assertTrue($lock->get());

        try {
            $response = $this->token('normal');
        } finally {
            $lock->release();
        }

        $this->assertEquals(422, $response->getStatusCode(), (string) $response->getBody());
        $error = json_decode((string) $response->getBody(), true)['errors'][0];
        $this->assertEquals('two_factor_required', $error['detail']);
        $this->assertArrayNotHasKey('securityKey', $error['meta'] ?? []);
    }

    #[Test]
    public function the_error_is_unchanged_for_users_without_keys()
    {
        $response = $this->token('other');

        $this->assertEquals(422, $response->getStatusCode());

        $error = json_decode((string) $response->getBody(), true)['errors'][0];
        $this->assertEquals('two_factor_required', $error['detail']);
        $this->assertArrayNotHasKey('meta', $error);
    }

    #[Test]
    public function the_error_keeps_its_shape_when_keys_are_offered()
    {
        $error = json_decode((string) $this->token('normal')->getBody(), true)['errors'][0];

        $this->assertEquals('422', $error['status']);
        $this->assertEquals('validation_error', $error['code']);
        $this->assertEquals('two_factor_required', $error['detail']);
        $this->assertEquals('/data/attributes/twoFactorToken', $error['source']['pointer']);
    }

    #[Test]
    public function a_wrong_password_reveals_no_keys()
    {
        $response = $this->send($this->request('POST', '/api/token', [
            'json' => ['identification' => 'normal', 'password' => 'wrong'],
        ]));

        $this->assertEquals(401, $response->getStatusCode());
        $this->assertNull($this->assertionOptionsFrom($response));
    }

    #[Test]
    public function a_key_logs_the_user_in_through_the_api()
    {
        $response = $this->token('normal', $this->key->get($this->loginChallenge()));

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals(2, json_decode((string) $response->getBody(), true)['userId']);
    }

    #[Test]
    public function a_key_logs_the_user_in_through_the_forum()
    {
        $response = $this->send($this->request('POST', '/login', [
            'json' => ['identification' => 'normal', 'password' => 'too-obscure', 'twoFactorToken' => $this->key->get($this->forumLoginChallenge())],
        ]));

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function the_forum_login_passes_the_keys_on()
    {
        $this->assertEquals('localhost', $this->forumLoginChallenge()['rpId']);
    }

    #[Test]
    public function using_a_key_records_its_counter_and_when_it_was_used()
    {
        $this->token('normal', $this->key->get($this->loginChallenge()));

        $stored = SecurityKey::query()->findOrFail(1);
        $this->assertEquals($this->key->signCount, $stored->sign_count);
        $this->assertNotNull($stored->last_used_at);
    }

    #[Test]
    public function an_assertion_cannot_be_replayed()
    {
        $assertion = $this->key->get($this->loginChallenge());

        $this->assertEquals(200, $this->token('normal', $assertion)->getStatusCode());
        $this->assertTwoFactorIncorrect($this->token('normal', $assertion));
    }

    #[Test]
    public function a_challenge_the_server_did_not_issue_is_refused()
    {
        $this->assertTwoFactorIncorrect($this->token('normal', $this->key->get(['challenge' => SoftwareAuthenticator::base64url(random_bytes(32))])));
    }

    #[Test]
    public function another_users_challenge_is_refused()
    {
        $this->prepareDatabase([SecurityKey::class => [$this->securityKeyRow(new SoftwareAuthenticator(), 3, 2)]]);

        $othersChallenge = $this->loginChallenge('other');

        $this->assertTwoFactorIncorrect($this->token('normal', $this->key->get($othersChallenge)));
    }

    #[Test]
    public function another_users_key_does_not_log_in()
    {
        $othersKey = new SoftwareAuthenticator();
        $this->prepareDatabase([SecurityKey::class => [$this->securityKeyRow($othersKey, 3, 2)]]);

        $this->assertTwoFactorIncorrect($this->token('normal', $othersKey->get($this->loginChallenge())));
    }

    #[Test]
    public function an_unregistered_key_does_not_log_in()
    {
        $this->assertTwoFactorIncorrect($this->token('normal', (new SoftwareAuthenticator())->get($this->loginChallenge())));
    }

    #[Test]
    public function an_assertion_for_another_site_is_refused()
    {
        $this->assertTwoFactorIncorrect($this->token('normal', $this->key->get($this->loginChallenge(), 'http://localhost.evil.example')));
        $this->assertTwoFactorIncorrect($this->token('normal', $this->key->get($this->loginChallenge(), 'https://localhost')));
        $this->assertTwoFactorIncorrect($this->token('normal', $this->key->get($this->loginChallenge(), null, 'evil.example')));
    }

    #[Test]
    public function the_key_must_be_touched()
    {
        $this->assertTwoFactorIncorrect($this->token('normal', $this->key->get($this->loginChallenge(), null, null, false)));
    }

    #[Test]
    public function a_cloned_key_is_refused()
    {
        $this->key->signCount = 10;
        $this->app();
        SecurityKey::query()->whereKey(1)->update(['sign_count' => 20]);

        $this->assertTwoFactorIncorrect($this->token('normal', $this->key->get($this->loginChallenge())));
    }

    #[Test]
    public function a_tampered_signature_is_refused()
    {
        $assertion = json_decode($this->key->get($this->loginChallenge()), true);
        $assertion['signature'] = SoftwareAuthenticator::base64url(random_bytes(70));

        $this->assertTwoFactorIncorrect($this->token('normal', json_encode($assertion)));
    }

    #[Test]
    public function malformed_assertions_are_refused()
    {
        $this->loginChallenge();

        foreach (['{"type":"webauthn"}', '{"type":"webauthn","id":[],"clientDataJSON":1}', '{', '{"type":"webauthn","id":"x","clientDataJSON":"e30","authenticatorData":"","signature":""}'] as $assertion) {
            $this->assertTwoFactorIncorrect($this->token('normal', $assertion), $assertion);
        }
    }

    #[Test]
    public function failed_keys_count_towards_the_code_limit()
    {
        // Challenges first: failed codes also count towards core's login limit, which then refuses them.
        $challenges = array_map(fn () => $this->loginChallenge(), range(1, 6));

        foreach (range(0, 4) as $attempt) {
            $this->assertTwoFactorIncorrect($this->token('normal', (new SoftwareAuthenticator())->get($challenges[$attempt])), "Attempt $attempt");
        }

        // From another address, so that core's limit for one account from one address doesn't apply.
        $this->assertEquals(429, $this->token('normal', $this->key->get($challenges[5]), '192.0.2.10')->getStatusCode());
    }

    #[Test]
    public function a_wrong_answer_comes_with_a_new_challenge()
    {
        $response = $this->token('normal', (new SoftwareAuthenticator())->get($this->loginChallenge()));

        $this->assertTwoFactorIncorrect($response);

        $options = $this->assertionOptionsFrom($response);
        $this->assertNotNull($options);
        $this->assertEquals(200, $this->token('normal', $this->key->get($options))->getStatusCode());
    }

    #[Test]
    public function a_wrong_code_comes_with_no_challenge_for_users_without_keys()
    {
        $response = $this->token('other', $this->wrongCode());

        $this->assertTwoFactorIncorrect($response);
        $this->assertNull($this->assertionOptionsFrom($response));
    }

    #[Test]
    public function only_the_latest_challenges_are_kept()
    {
        $oldest = $this->loginChallenge();

        foreach (range(1, SecurityKeys::MAX_CHALLENGES) as $i) {
            $latest = $this->loginChallenge();
        }

        $this->assertTwoFactorIncorrect($this->token('normal', $this->key->get($oldest)));
        $this->assertEquals(200, $this->token('normal', $this->key->get($latest))->getStatusCode());
    }

    #[Test]
    public function an_ed25519_key_logs_in()
    {
        $edKey = new SoftwareAuthenticator(algorithm: 'ed25519');
        $this->prepareDatabase([SecurityKey::class => [$this->securityKeyRow($edKey, 2, 2)]]);

        $this->assertEquals(200, $this->token('normal', $edKey->get($this->loginChallenge()))->getStatusCode());
    }

    #[Test]
    public function a_malformed_ed25519_signature_is_refused_without_an_error()
    {
        $edKey = new SoftwareAuthenticator(algorithm: 'ed25519');
        $this->prepareDatabase([SecurityKey::class => [$this->securityKeyRow($edKey, 2, 2)]]);

        $assertion = json_decode($edKey->get($this->loginChallenge()), true);
        $assertion['signature'] = SoftwareAuthenticator::base64url('short');

        $this->assertTwoFactorIncorrect($this->token('normal', json_encode($assertion)));
    }

    #[Test]
    public function the_app_code_still_works_for_users_with_keys()
    {
        $this->assertEquals(200, $this->token('normal', $this->correctCode())->getStatusCode());
    }

    protected function token(string $identification, ?string $twoFactorToken = null, ?string $ip = null): ResponseInterface
    {
        $request = $this->request('POST', '/api/token', [
            'json' => array_filter(['identification' => $identification, 'password' => 'too-obscure', 'twoFactorToken' => $twoFactorToken]),
        ]);

        if ($ip) {
            $request = new ServerRequest(['REMOTE_ADDR' => $ip], [], $request->getUri(), $request->getMethod(), $request->getBody(), $request->getHeaders());
        }

        return $this->send($request);
    }

    /**
     * @return array<string, mixed>
     */
    protected function forumLoginChallenge(): array
    {
        $response = $this->send($this->request('POST', '/login', [
            'json' => ['identification' => 'normal', 'password' => 'too-obscure'],
        ]));

        $this->assertEquals(422, $response->getStatusCode());

        return $this->assertionOptionsFrom($response);
    }

    protected function assertTwoFactorIncorrect(ResponseInterface $response, string $message = ''): void
    {
        $this->assertEquals(422, $response->getStatusCode(), $message.' '.$response->getBody());
        $this->assertEquals('two_factor_incorrect', json_decode((string) $response->getBody(), true)['errors'][0]['detail'], $message);
    }
}
