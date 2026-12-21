<?php

/*
 * This file is part of ianm/twofactor.
 *
 * Copyright (c) 2023 IanM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace IanM\TwoFactor\Tests\Integration\OAuth\Stubs;

use League\OAuth2\Client\Provider\ResourceOwnerInterface;
use League\OAuth2\Client\Token\AccessTokenInterface;

class FakeAccessToken implements AccessTokenInterface
{
    public function getToken(): string
    {
        return 'fake-token';
    }

    public function getRefreshToken(): ?string
    {
        return null;
    }

    public function getExpires(): ?int
    {
        return null;
    }

    public function hasExpired(): bool
    {
        return false;
    }

    public function getValues(): array
    {
        return [];
    }

    public function __toString(): string
    {
        return 'fake-token';
    }

    public function jsonSerialize(): mixed
    {
        return ['access_token' => 'fake-token'];
    }
}

class FakeResourceOwner implements ResourceOwnerInterface
{
    public function __construct(private string $id = 'fake-id')
    {
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function toArray(): array
    {
        return ['id' => $this->id];
    }
}

namespace IanM\TwoFactor\Tests\Integration\OAuth;

use Carbon\Carbon;
use Flarum\Extend;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\LoginProvider;
use Flarum\User\User;
use FoF\OAuth\Controllers\AbstractOAuthController;
use FoF\OAuth\Events\OAuthLoginSuccessful;
use IanM\TwoFactor\Model\SecurityKey;
use IanM\TwoFactor\Model\TwoFactor;
use IanM\TwoFactor\OAuth\TwoFactorOAuthCheck;
use IanM\TwoFactor\OAuth\TwoFactorOAuthListener;
use IanM\TwoFactor\Tests\integration\GeneratesTwoFactorCodes;
use IanM\TwoFactor\Tests\Integration\OAuth\Stubs\FakeAccessToken;
use IanM\TwoFactor\Tests\Integration\OAuth\Stubs\FakeResourceOwner;
use IanM\TwoFactor\Tests\integration\SoftwareAuthenticator;
use IanM\TwoFactor\Tests\integration\UsesSecurityKeys;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Cache\Store as CacheStore;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Session\Store as SessionStore;
use Laminas\Diactoros\ServerRequest;
use League\OAuth2\Client\Provider\ResourceOwnerInterface;
use League\OAuth2\Client\Token\AccessTokenInterface;
use PHPUnit\Framework\Attributes\Test;

class OAuthTwoFactorTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use GeneratesTwoFactorCodes;
    use UsesSecurityKeys;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-oauth', 'ianm-twofactor');

        $this->extend(
            (new Extend\Csrf)
                ->exemptRoute('twoFactor.oauth.verify')
        );

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
            TwoFactor::class => [
                [
                    'id' => 1,
                    'user_id' => 2,
                    'secret' => 'OIZ2R42HL2ZNUJNJU72P4EK26CQSD5JLEC7AVH7BCBJKRCUBUPLHXQ4TCAYVFZPDAGH3QDPHWABLMT36QAKTIFPNL5NKTR2BGVIY3GY',
                    'backup_codes' => '[]',
                    'is_active' => true,
                    'created_at' => Carbon::now(),
                    'updated_at' => Carbon::now(),
                ],
            ],
            LoginProvider::class => [
                [
                    'id' => 1,
                    'user_id' => 2,
                    'provider' => 'github',
                    'identifier' => 'gh-user-123',
                    'created_at' => Carbon::now(),
                    'last_login_at' => Carbon::now(),
                ],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        $this->app()->getContainer()->make(Repository::class)->clear();

        parent::tearDown();
    }

    private function makeOAuthEvent(string $provider = 'github', string $identifier = 'gh-user-123'): OAuthLoginSuccessful
    {
        return new OAuthLoginSuccessful(
            token: new FakeAccessToken(),
            userResource: new FakeResourceOwner($identifier),
            providerName: $provider,
            identifier: $identifier,
        );
    }

    /**
     * Create a real session store via the session manager and bind a fake PSR-7
     * request to 'fof-oauth-request' so TwoFactorOAuthListener can find it.
     */
    private function makeSessionAndBindRequest(): SessionStore
    {
        /** @var SessionStore $session */
        $session = $this->app()->getContainer()->make('session')->driver();
        $session->setId(null); // generate a fresh ID

        $request = (new ServerRequest([], [], '/', 'GET'))
            ->withAttribute('session', $session);

        $this->app()->getContainer()->instance('fof-oauth-request', $request);

        return $session;
    }

    // -------------------------------------------------------------------------
    // TwoFactorOAuthListener tests
    // -------------------------------------------------------------------------

    #[Test]
    public function listener_does_nothing_for_user_without_2fa(): void
    {
        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'no2fa', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'no2fa@example.com', 'is_email_confirmed' => 1],
            ],
            LoginProvider::class => [
                ['id' => 2, 'user_id' => 3, 'provider' => 'github', 'identifier' => 'gh-no2fa', 'created_at' => Carbon::now(), 'last_login_at' => Carbon::now()],
            ],
        ]);

        $session = $this->makeSessionAndBindRequest();

        $events = $this->app()->getContainer()->make(Dispatcher::class);
        $events->dispatch($this->makeOAuthEvent('github', 'gh-no2fa'));

        $this->assertNull($session->get(TwoFactorOAuthListener::SESSION_KEY_INTERCEPT));

        $cache = $this->app()->getContainer()->make(CacheStore::class);
        $this->assertNull($cache->get('oauth_data_'.$session->getId()));
    }

    #[Test]
    public function listener_sets_intercept_and_caches_oauth_data_for_user_with_2fa(): void
    {
        $session = $this->makeSessionAndBindRequest();

        $events = $this->app()->getContainer()->make(Dispatcher::class);
        $events->dispatch($this->makeOAuthEvent('github', 'gh-user-123'));

        $this->assertEquals('github', $session->get(TwoFactorOAuthListener::SESSION_KEY_INTERCEPT));

        $cache = $this->app()->getContainer()->make(CacheStore::class);
        $oauthData = $cache->get('oauth_data_'.$session->getId());

        $this->assertNotNull($oauthData);
        $this->assertEquals('github', $oauthData['provider']);
        $this->assertEquals(2, $oauthData['userId']);
        $this->assertInstanceOf(AccessTokenInterface::class, $oauthData['token']);
        $this->assertInstanceOf(ResourceOwnerInterface::class, $oauthData['resourceOwner']);
    }

    #[Test]
    public function listener_does_not_intercept_when_twofa_cleared_flag_is_set(): void
    {
        $session = $this->makeSessionAndBindRequest();
        $session->put(TwoFactorOAuthCheck::CACHE_KEY_CLEARED, true);

        $events = $this->app()->getContainer()->make(Dispatcher::class);
        $events->dispatch($this->makeOAuthEvent('github', 'gh-user-123'));

        // Flag should have been consumed
        $this->assertNull($session->get(TwoFactorOAuthCheck::CACHE_KEY_CLEARED));
        // Intercept should NOT have been set
        $this->assertNull($session->get(TwoFactorOAuthListener::SESSION_KEY_INTERCEPT));
    }

    #[Test]
    public function listener_does_nothing_for_unknown_provider_identifier(): void
    {
        $session = $this->makeSessionAndBindRequest();

        $events = $this->app()->getContainer()->make(Dispatcher::class);
        $events->dispatch($this->makeOAuthEvent('github', 'nobody'));

        $this->assertNull($session->get(TwoFactorOAuthListener::SESSION_KEY_INTERCEPT));
    }

    // -------------------------------------------------------------------------
    // TwoFactorOAuthVerifyController tests
    // -------------------------------------------------------------------------

    #[Test]
    public function verify_controller_redirects_back_when_token_is_missing(): void
    {
        $response = $this->send(
            $this->request('POST', '/twofactor/oauth/verify', [
                'json' => [],
            ])
        );

        $this->assertEquals(302, $response->getStatusCode());
        $this->assertStringContainsString('twofactor/oauth/verify', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function verify_controller_redirects_back_when_oauth_session_has_expired(): void
    {
        $response = $this->send(
            $this->request('POST', '/twofactor/oauth/verify', [
                'json' => ['twoFactorToken' => '123456'],
            ])
        );

        $this->assertEquals(302, $response->getStatusCode());
        $this->assertStringContainsString('twofactor/oauth/verify', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function verify_controller_redirects_back_on_invalid_totp(): void
    {
        $getResponse = $this->send($this->request('GET', '/twofactor/oauth/verify'));
        $this->assertEquals(200, $getResponse->getStatusCode());

        $sessionId = $this->extractSessionId($getResponse);
        $this->assertNotNull($sessionId, 'Could not extract session ID from GET response.');

        $cache = $this->app()->getContainer()->make(CacheStore::class);
        $cache->put('oauth_data_'.$sessionId, [
            'token' => new FakeAccessToken(),
            'resourceOwner' => new FakeResourceOwner('gh-user-123'),
            'provider' => 'github',
            'userId' => 2,
        ], AbstractOAuthController::$OAUTH_DATA_CACHE_LIFETIME);

        $postResponse = $this->send(
            $this->request('POST', '/twofactor/oauth/verify', [
                'cookiesFrom' => $getResponse,
                'json' => ['twoFactorToken' => '000000'],
            ])
        );

        $this->assertEquals(302, $postResponse->getStatusCode());
        $this->assertStringContainsString('twofactor/oauth/verify', $postResponse->getHeaderLine('Location'));
    }

    #[Test]
    public function verify_page_marks_the_visitor_as_a_guest(): void
    {
        $response = $this->send($this->request('GET', '/twofactor/oauth/verify'));

        $this->assertMatchesRegularExpression('/<html\b[^>]*\bclass="guest-user"/', (string) $response->getBody());
    }

    #[Test]
    public function verify_controller_limits_wrong_codes(): void
    {
        [$getResponse] = $this->startOAuthVerification();

        foreach (range(1, 5) as $attempt) {
            $response = $this->sendOAuthCode($getResponse, $this->wrongCode());

            $this->assertStringContainsString('twofactor/oauth/verify', $response->getHeaderLine('Location'), "Attempt $attempt");
        }

        $response = $this->sendOAuthCode($getResponse, $this->correctCode());

        $this->assertEquals(302, $response->getStatusCode());
        $this->assertStringContainsString('twofactor/oauth/verify', $response->getHeaderLine('Location'));

        $page = $this->send($this->request('GET', '/twofactor/oauth/verify', ['cookiesFrom' => $getResponse]));
        $this->assertStringContainsString('Too many incorrect', (string) $page->getBody());
    }

    #[Test]
    public function verify_controller_accepts_the_right_code_below_the_limit(): void
    {
        [$getResponse] = $this->startOAuthVerification();

        foreach (range(1, 4) as $attempt) {
            $this->sendOAuthCode($getResponse, $this->wrongCode());
        }

        $response = $this->sendOAuthCode($getResponse, $this->correctCode());

        $this->assertEquals(302, $response->getStatusCode());
        $this->assertStringContainsString('/auth/github', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function verify_page_offers_the_users_security_keys(): void
    {
        $this->prepareDatabase([SecurityKey::class => [$this->securityKeyRow(new SoftwareAuthenticator(), 2, 1, 'My key', 1)]]);

        [$getResponse] = $this->startOAuthVerification();

        $page = (string) $this->send($this->request('GET', '/twofactor/oauth/verify', ['cookiesFrom' => $getResponse]))->getBody();

        $this->assertMatchesRegularExpression('/data-security-key-options="[^"]+"/', $page);
    }

    #[Test]
    public function verify_page_offers_no_keys_before_the_oauth_login(): void
    {
        $this->prepareDatabase([SecurityKey::class => [$this->securityKeyRow(new SoftwareAuthenticator(), 2, 1, 'My key', 1)]]);

        $page = (string) $this->send($this->request('GET', '/twofactor/oauth/verify'))->getBody();

        $this->assertStringNotContainsString('TwoFactor-securityKey', $page);
    }

    #[Test]
    public function verify_controller_accepts_a_security_key(): void
    {
        $key = new SoftwareAuthenticator();
        $this->prepareDatabase([SecurityKey::class => [$this->securityKeyRow($key, 2, 1, 'My key', 1)]]);

        [$getResponse] = $this->startOAuthVerification();

        $page = (string) $this->send($this->request('GET', '/twofactor/oauth/verify', ['cookiesFrom' => $getResponse]))->getBody();
        preg_match('/data-security-key-options="([^"]*)"/', $page, $matches);
        $options = json_decode(html_entity_decode($matches[1], ENT_QUOTES), true)['publicKey'];

        $response = $this->sendOAuthCode($getResponse, $key->get($options));

        $this->assertEquals(302, $response->getStatusCode());
        $this->assertStringContainsString('/auth/github', $response->getHeaderLine('Location'));
    }

    /**
     * @return array{\Psr\Http\Message\ResponseInterface, string}
     */
    private function startOAuthVerification(): array
    {
        $getResponse = $this->send($this->request('GET', '/twofactor/oauth/verify'));
        $sessionId = $this->extractSessionId($getResponse);
        $this->assertNotNull($sessionId);

        $this->app()->getContainer()->make(CacheStore::class)->put('oauth_data_'.$sessionId, [
            'token' => new FakeAccessToken(),
            'resourceOwner' => new FakeResourceOwner('gh-user-123'),
            'provider' => 'github',
            'userId' => 2,
        ], AbstractOAuthController::$OAUTH_DATA_CACHE_LIFETIME);

        return [$getResponse, $sessionId];
    }

    private function sendOAuthCode(\Psr\Http\Message\ResponseInterface $getResponse, string $code): \Psr\Http\Message\ResponseInterface
    {
        return $this->send(
            $this->request('POST', '/twofactor/oauth/verify', [
                'cookiesFrom' => $getResponse,
                'json' => ['twoFactorToken' => $code],
            ])
        );
    }

    private function extractSessionId(\Psr\Http\Message\ResponseInterface $response): ?string
    {
        foreach ($response->getHeader('Set-Cookie') as $cookie) {
            if (preg_match('/^flarum_session=([^;]+)/', $cookie, $matches)) {
                return urldecode($matches[1]);
            }
        }

        return null;
    }
}
