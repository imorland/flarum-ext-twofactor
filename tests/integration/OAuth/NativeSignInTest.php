<?php

/*
 * This file is part of ianm/twofactor.
 *
 * Copyright (c) 2023 IanM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace IanM\TwoFactor\Tests\integration\OAuth;

use Carbon\Carbon;
use Firebase\JWT\JWT;
use Flarum\Extend;
use Flarum\Forum\Auth\Registration;
use Flarum\Group\Group;
use Flarum\Http\AccessToken;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\LoginProvider;
use Flarum\User\Throttler\LoginThrottler;
use Flarum\User\User;
use FoF\OAuth\Extend\RegisterProvider;
use FoF\OAuth\NativeSignIn\IdTokenVerifier;
use FoF\OAuth\NativeSignIn\NativeApp;
use FoF\OAuth\NativeSignIn\SupportsNativeSignIn;
use FoF\OAuth\Provider;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use IanM\TwoFactor\Extend\TwoFactor as TwoFactorExtender;
use IanM\TwoFactor\Model\TwoFactor;
use IanM\TwoFactor\Tests\integration\GeneratesTwoFactorCodes;
use Illuminate\Contracts\Cache\Repository;
use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\GenericResourceOwner;
use League\OAuth2\Client\Provider\ResourceOwnerInterface;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class NativeProvider extends Provider implements SupportsNativeSignIn
{
    public function name(): string
    {
        return 'native';
    }

    public function link(): string
    {
        return 'https://id.example';
    }

    public function fields(): array
    {
        return [];
    }

    public function pkceEnabled(): bool
    {
        return true;
    }

    public function provider(string $redirectUri): ?AbstractProvider
    {
        return null;
    }

    public function suggestions(Registration $registration, mixed $user, string $token): void
    {
        $registration->provideTrustedEmail($user->toArray()['email']);
    }

    public function nativeApp(): NativeApp
    {
        return new NativeApp('https://id.example', 'https://id.example/jwks', ['the-app']);
    }

    public function nativeResourceOwner(array $claims): ResourceOwnerInterface
    {
        return new GenericResourceOwner($claims, 'sub');
    }
}

class NativeSignInTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use GeneratesTwoFactorCodes;

    private static ?\OpenSSLAsymmetricKey $key = null;

    protected function setUp(): void
    {
        parent::setUp();

        self::$key ??= openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);

        $this->extension('fof-oauth', 'ianm-twofactor');
        $this->extend(new RegisterProvider(NativeProvider::class));
        $this->setting('fof-oauth.native', '1');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'without', 'email' => 'without@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'unlinked', 'email' => 'unlinked@machine.local', 'is_email_confirmed' => 1],
            ],
            TwoFactor::class => [$this->twoFactorRow(2), $this->twoFactorRow(4)],
            LoginProvider::class => [
                ['id' => 1, 'user_id' => 2, 'provider' => 'native', 'identifier' => 'with', 'created_at' => Carbon::now()],
                ['id' => 2, 'user_id' => 3, 'provider' => 'native', 'identifier' => 'without', 'created_at' => Carbon::now()],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        $this->app()->getContainer()->make(Repository::class)->clear();

        parent::tearDown();
    }

    private function idToken(string $sub, array $claims = []): string
    {
        return JWT::encode([
            'iss' => 'https://id.example',
            'aud' => 'the-app',
            'sub' => $sub,
            'iat' => time(),
            'exp' => time() + 600,
            'jti' => bin2hex(random_bytes(8)),
            ...$claims,
        ], self::$key, 'RS256', 'k');
    }

    private function signIn(string $sub, array $body = [], array $claims = []): ResponseInterface
    {
        return $this->exchange($this->idToken($sub, $claims), $body);
    }

    private function exchange(string $idToken, array $body = []): ResponseInterface
    {
        $rsa = openssl_pkey_get_details(self::$key)['rsa'];
        $jwks = ['keys' => [['kty' => 'RSA', 'kid' => 'k', 'n' => JWT::urlsafeB64Encode($rsa['n']), 'e' => JWT::urlsafeB64Encode($rsa['e'])]]];
        $container = $this->app()->getContainer();

        $container->instance(IdTokenVerifier::class, new IdTokenVerifier(
            $container->make(Repository::class),
            new Client(['handler' => fn () => Create::promiseFor(new Response(200, [], (string) json_encode($jwks)))])
        ));

        return $this->send($this->request('POST', '/api/fof/oauth/native/token')->withParsedBody([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:token-exchange',
            'subject_token' => $idToken,
            'subject_token_type' => 'urn:ietf:params:oauth:token-type:id_token',
            ...$body,
        ]));
    }

    private function assertRefused(string $error, ResponseInterface $response, int $status = 400): void
    {
        $body = (string) $response->getBody();

        $this->assertSame([$status, $error], [$response->getStatusCode(), json_decode($body, true)['error'] ?? null], $body);
        $this->assertSame(0, AccessToken::query()->count());
    }

    private function assertSignedIn(int $userId, ResponseInterface $response): void
    {
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame((string) $userId, json_decode((string) $response->getBody(), true)['user_id']);
    }

    #[Test]
    public function a_member_with_2fa_is_asked_for_a_code_and_signed_in_with_the_right_one()
    {
        $idToken = $this->idToken('with');

        $this->assertRefused('two_factor_required', $this->exchange($idToken));
        $this->assertRefused('two_factor_incorrect', $this->exchange($idToken, ['twoFactorToken' => $this->wrongCode()]));
        $this->assertSignedIn(2, $this->exchange($idToken, ['twoFactorToken' => $this->correctCode()]));
    }

    #[Test]
    public function a_backup_code_signs_in_once()
    {
        $this->app();
        TwoFactor::query()->where('user_id', 2)->update(['backup_codes' => json_encode([password_hash('backup-code', PASSWORD_BCRYPT)])]);

        $this->assertSignedIn(2, $this->signIn('with', ['twoFactorToken' => 'backup-code']));

        AccessToken::query()->delete();
        $this->assertRefused('two_factor_incorrect', $this->signIn('with', ['twoFactorToken' => 'backup-code']));
    }

    #[Test]
    public function a_code_that_is_not_text_counts_as_none()
    {
        $this->assertRefused('two_factor_required', $this->signIn('with', ['twoFactorToken' => [$this->correctCode()]]));
    }

    #[Test]
    public function an_account_is_not_linked_by_email_without_a_code()
    {
        $claims = ['email' => 'unlinked@machine.local', 'email_verified' => true];

        $this->assertRefused('two_factor_required', $this->signIn('new', claims: $claims));
        $this->assertFalse(LoginProvider::query()->where('identifier', 'new')->exists());

        $this->assertSignedIn(4, $this->signIn('new', ['twoFactorToken' => $this->correctCode()], $claims));
    }

    #[Test]
    public function members_without_2fa_and_new_members_are_not_asked()
    {
        $this->assertSignedIn(3, $this->signIn('without'));

        $response = $this->signIn('new', ['username' => 'newcomer'], ['email' => 'new@machine.local', 'email_verified' => true]);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function wrong_codes_count_towards_the_limit_shared_with_the_website()
    {
        for ($i = 0; $i < LoginThrottler::$maxAttempts; $i++) {
            $this->send($this->request('POST', '/api/token', ['json' => [
                'identification' => 'normal',
                'password' => 'too-obscure',
                'twoFactorToken' => $this->wrongCode(),
            ]]));
        }

        $this->assertRefused('too_many_attempts', $this->signIn('with', ['twoFactorToken' => $this->correctCode()]), 429);
    }

    #[Test]
    public function wrong_codes_in_the_app_are_limited_for_longer_than_the_websites_window()
    {
        for ($i = 0; $i < LoginThrottler::$maxAttempts; $i++) {
            $this->assertRefused('two_factor_incorrect', $this->signIn('with', ['twoFactorToken' => $this->wrongCode()]));
        }

        $this->assertRefused('too_many_attempts', $this->signIn('with', ['twoFactorToken' => $this->correctCode()]), 429);

        Carbon::setTestNow(Carbon::now()->addSeconds(LoginThrottler::$decaySeconds + 1));

        try {
            $this->assertRefused('too_many_attempts', $this->signIn('with', ['twoFactorToken' => $this->correctCode()]), 429);
        } finally {
            Carbon::setTestNow();
        }
    }

    #[Test]
    public function a_member_whose_group_requires_2fa_has_to_set_it_up_on_the_website_first()
    {
        $this->app();
        Group::query()->whereKey(Group::MODERATOR_ID)->update(['tfa_required' => true]);
        User::query()->findOrFail(3)->groups()->attach(Group::MODERATOR_ID);

        $this->assertRefused('two_factor_setup_required', $this->signIn('without'), 403);
    }

    #[Test]
    public function a_new_member_given_a_group_that_requires_2fa_has_to_set_it_up_first_too()
    {
        $this->setting('fof-oauth.native.group', (string) Group::MODERATOR_ID);
        $this->app();
        Group::query()->whereKey(Group::MODERATOR_ID)->update(['tfa_required' => true]);

        $this->assertRefused('two_factor_setup_required', $this->signIn('new', ['username' => 'newcomer'], ['email' => 'new@machine.local', 'email_verified' => true]), 403);
        $this->assertTrue(User::query()->where('username', 'newcomer')->firstOrFail()->groups()->whereKey(Group::MODERATOR_ID)->exists());
    }

    #[Test]
    public function a_provider_2fa_is_disabled_for_does_not_ask_for_a_code_but_the_groups_requirement_stays()
    {
        $this->extend((new Extend\Conditional())->whenExtensionEnabled('ianm-twofactor', fn () => [
            (new TwoFactorExtender())->disable('native'),
        ]));

        $this->assertSignedIn(2, $this->signIn('with'));

        AccessToken::query()->delete();
        Group::query()->whereKey(Group::MODERATOR_ID)->update(['tfa_required' => true]);
        User::query()->findOrFail(3)->groups()->attach(Group::MODERATOR_ID);
        $this->assertRefused('two_factor_setup_required', $this->signIn('without'), 403);
    }
}
