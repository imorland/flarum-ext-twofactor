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
use Flarum\Extend;
use Flarum\Forum\LogInValidator;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use IanM\TwoFactor\Model\TwoFactor;
use IanM\TwoFactor\Tests\integration\GeneratesTwoFactorCodes;
use Illuminate\Validation\Validator;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

/**
 * Captcha extensions (fof/recaptcha) add their rule to the LogInValidator, which
 * the 2FA step must only skip for a login that already passed it.
 */
class LoginCaptchaTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use GeneratesTwoFactorCodes;

    public function setUp(): void
    {
        parent::setUp();

        $this->extend(
            (new Extend\Csrf)->exemptRoute('login'),
            (new Extend\Validator(LogInValidator::class))
                ->configure(function ($flarumValidator, Validator $validator) {
                    $validator->addRules(['captcha' => ['required', 'in:solved']]);
                })
        );

        $this->extension('ianm-twofactor');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'normal2', 'password' => $this->normalUser()['password'], 'email' => 'normal2@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'normal3', 'password' => $this->normalUser()['password'], 'email' => 'normal3@machine.local', 'is_email_confirmed' => 1],
            ],
            TwoFactor::class => [
                $this->twoFactorRow(2),
                $this->twoFactorRow(4),
            ],
        ]);
    }

    protected function login(array $json, ?ResponseInterface $previous = null): ResponseInterface
    {
        $request = $this->request('POST', '/login', ['json' => $json]);

        if ($previous) {
            $request = $this->requestWithCookiesFrom($request, $previous);
        }

        return $this->send($request);
    }

    protected function assertCaptchaRefused(ResponseInterface $response): void
    {
        $this->assertEquals(422, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals('/data/attributes/captcha', json_decode((string) $response->getBody(), true)['errors'][0]['source']['pointer']);
    }

    protected function assertRestartRequired(ResponseInterface $response): void
    {
        $this->assertEquals(422, $response->getStatusCode(), (string) $response->getBody());

        $error = json_decode((string) $response->getBody(), true)['errors'][0];

        $this->assertEquals('two_factor_restart', $error['detail']);
        $this->assertEquals('/data/attributes/twoFactorToken', $error['source']['pointer']);
    }

    #[Test]
    public function captcha_is_required_without_a_2fa_code()
    {
        $this->assertCaptchaRefused($this->login(['identification' => 'normal2', 'password' => 'too-obscure']));
    }

    #[Test]
    public function a_2fa_code_does_not_skip_the_captcha_for_a_user_without_2fa()
    {
        $this->assertRestartRequired($this->login(['identification' => 'normal2', 'password' => 'too-obscure', 'twoFactorToken' => 'x']));
    }

    #[Test]
    public function a_2fa_code_does_not_skip_the_captcha_without_a_first_step()
    {
        $this->assertRestartRequired($this->login(['identification' => 'normal', 'password' => 'too-obscure', 'twoFactorToken' => $this->correctCode()]));
    }

    #[Test]
    public function the_2fa_step_does_not_ask_for_the_captcha_again()
    {
        $first = $this->login(['identification' => 'normal', 'password' => 'too-obscure', 'captcha' => 'solved']);

        $this->assertEquals('two_factor_required', json_decode((string) $first->getBody(), true)['errors'][0]['detail']);

        $second = $this->login(['identification' => 'normal', 'password' => 'too-obscure', 'twoFactorToken' => $this->correctCode()], $first);

        $this->assertEquals(200, $second->getStatusCode(), (string) $second->getBody());
        $this->assertEquals(2, json_decode((string) $second->getBody(), true)['userId']);
    }

    #[Test]
    public function the_2fa_step_can_be_retried_after_a_wrong_code()
    {
        $first = $this->login(['identification' => 'normal', 'password' => 'too-obscure', 'captcha' => 'solved']);
        $wrong = $this->login(['identification' => 'normal', 'password' => 'too-obscure', 'twoFactorToken' => $this->wrongCode()], $first);

        $this->assertEquals('two_factor_incorrect', json_decode((string) $wrong->getBody(), true)['errors'][0]['detail']);

        $right = $this->login(['identification' => 'normal', 'password' => 'too-obscure', 'twoFactorToken' => $this->correctCode()], $first);

        $this->assertEquals(200, $right->getStatusCode(), (string) $right->getBody());
    }

    #[Test]
    public function a_first_step_for_one_user_does_not_skip_the_captcha_for_another()
    {
        $first = $this->login(['identification' => 'normal', 'password' => 'too-obscure', 'captcha' => 'solved']);

        $this->assertRestartRequired($this->login(['identification' => 'normal3', 'password' => 'too-obscure', 'twoFactorToken' => $this->correctCode()], $first));
        $this->assertRestartRequired($this->login(['identification' => 'normal2', 'password' => 'too-obscure', 'twoFactorToken' => 'x'], $first));
    }

    #[Test]
    public function the_first_step_stops_counting_once_it_expires()
    {
        $first = $this->login(['identification' => 'normal', 'password' => 'too-obscure', 'captcha' => 'solved']);

        Carbon::setTestNow(Carbon::now()->addMinutes(11));

        try {
            $this->assertRestartRequired($this->login(['identification' => 'normal', 'password' => 'too-obscure', 'twoFactorToken' => $this->correctCode()], $first));
        } finally {
            Carbon::setTestNow();
        }
    }

    #[Test]
    public function a_first_step_in_another_session_does_not_count()
    {
        $this->login(['identification' => 'normal', 'password' => 'too-obscure', 'captcha' => 'solved']);

        $this->assertRestartRequired($this->login(['identification' => 'normal', 'password' => 'too-obscure', 'twoFactorToken' => $this->correctCode()]));
    }

    #[Test]
    public function the_first_step_is_used_up_by_logging_in()
    {
        $first = $this->login(['identification' => 'normal', 'password' => 'too-obscure', 'captcha' => 'solved']);
        $loggedIn = $this->login(['identification' => 'normal', 'password' => 'too-obscure', 'twoFactorToken' => $this->correctCode()], $first);

        $this->assertEquals(200, $loggedIn->getStatusCode(), (string) $loggedIn->getBody());

        $this->assertRestartRequired($this->login(['identification' => 'normal', 'password' => 'too-obscure', 'twoFactorToken' => $this->correctCode()], $loggedIn));
    }

    #[Test]
    public function login_rules_still_apply_with_turnstile_enabled()
    {
        // flectar-turnstile checks logins in its own middleware, and only when its
        // sign-in setting is on: it mustn't switch off other extensions' captchas.
        $this->extension('flectar-turnstile');

        $this->assertCaptchaRefused($this->login(['identification' => 'normal2', 'password' => 'too-obscure']));
        $this->assertRestartRequired($this->login(['identification' => 'normal2', 'password' => 'too-obscure', 'twoFactorToken' => 'x']));
    }
}
