<?php

/*
 * This file is part of ianm/twofactor.
 *
 * Copyright (c) 2023 IanM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace IanM\TwoFactor\Api\Controller;

use Carbon\Carbon;
use Flarum\Forum\Controller\LogInController;
use Flarum\Foundation\ValidationException;
use Flarum\Http\AccessToken;
use Flarum\Http\RememberAccessToken;
use Flarum\Http\RequestUtil;
use Flarum\User\Event\LoggedIn;
use Flarum\User\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Arr;
use Illuminate\Support\MessageBag;
use Illuminate\Validation\ValidationException as InvalidLogIn;
use Laminas\Diactoros\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;

class TwoFactorLogInController extends LogInController
{
    protected const PENDING_KEY = 'ianm_twofactor_pending_login';

    protected const PENDING_MINUTES = 10;

    public function handle(Request $request): ResponseInterface
    {
        $body = $request->getParsedBody();

        // HTML requests come from the server-rendered maintenance login page,
        // which needs errors in the session and a redirect, not a JSON response.
        $isHtmlRequest = RequestUtil::isHtmlRequest($request);

        if ($isHtmlRequest) {
            $validator = $this->validator->basic()->prepare($body)->validator();

            if (! $validator->passes()) {
                $request->getAttribute('session')->put('errors', $validator->errors());

                return $this->redirectToLogInPage();
            }
        } elseif (! $this->passedFirstStep($request, (array) $body)) {
            try {
                $this->validator->assertValid($body);
            } catch (InvalidLogIn $exception) {
                // The modal hides the captcha while it asks for the code, so it
                // has to go back to the first step to get a new one.
                if (! empty(Arr::get($body, 'twoFactorToken'))) {
                    throw new ValidationException(['twoFactorToken' => 'two_factor_restart']);
                }

                throw $exception;
            }
        }

        $response = $this->apiClient->withParentRequest($request)
            ->withBody($body)
            ->post('/token');

        $token = null;

        if ($response->getStatusCode() === 200) {
            $data = json_decode($response->getBody());

            $token = AccessToken::findValid($data->token);

            $session = $request->getAttribute('session');
            $session->forget(self::PENDING_KEY);
            $this->authenticator->logIn($session, $token);

            $this->events->dispatch(new LoggedIn($this->users->findOrFail($data->userId), $token));
        } elseif ($isHtmlRequest) {
            $request->getAttribute('session')->put('errors', $this->htmlErrorsFor($response));
        } elseif (empty(Arr::get($body, 'twoFactorToken')) && $this->requiresTwoFactor($response)) {
            $this->rememberFirstStep($request->getAttribute('session'), $this->findUser((array) $body));
        }

        if ($isHtmlRequest) {
            $response = $this->redirectToLogInPage();
        }

        if ($token instanceof RememberAccessToken) {
            $response = $this->rememberer->remember($response, $token);
        }

        return $response;
    }

    /**
     * The 2FA step resends the login without the captcha, whose responses are
     * single-use, so it may skip the validator only after this session passed
     * it for the same user.
     */
    protected function passedFirstStep(Request $request, array $body): bool
    {
        if (empty(Arr::get($body, 'twoFactorToken'))) {
            return false;
        }

        $pending = $request->getAttribute('session')->get(self::PENDING_KEY);

        if (! is_array($pending) || Arr::get($pending, 'expiresAt', 0) <= Carbon::now()->getTimestamp()) {
            return false;
        }

        return $this->findUser($body)?->id === Arr::get($pending, 'userId');
    }

    protected function rememberFirstStep(Session $session, ?User $user): void
    {
        if ($user) {
            $session->put(self::PENDING_KEY, [
                'userId' => $user->id,
                'expiresAt' => Carbon::now()->addMinutes(self::PENDING_MINUTES)->getTimestamp(),
            ]);
        }
    }

    protected function requiresTwoFactor(ResponseInterface $response): bool
    {
        if ($response->getStatusCode() !== 422) {
            return false;
        }

        $errors = Arr::get(json_decode((string) $response->getBody(), true) ?? [], 'errors', []);

        return Arr::get($errors, '0.detail') === 'two_factor_required';
    }

    protected function findUser(array $body): ?User
    {
        $identification = Arr::get($body, 'identification');

        return is_string($identification) && $identification !== ''
            ? $this->users->findByIdentification($identification)
            : null;
    }

    protected function htmlErrorsFor(ResponseInterface $response): MessageBag
    {
        return match ($response->getStatusCode()) {
            401 => new MessageBag(['identification' => $this->translator->trans('core.views.log_in.invalid_login_message')]),
            429 => new MessageBag(['identification' => $this->translator->trans('core.views.log_in.too_many_attempts_message')]),
            default => $this->validationErrorsFor($response),
        };
    }

    protected function validationErrorsFor(ResponseInterface $response): MessageBag
    {
        $errors = new MessageBag();

        foreach (Arr::get(json_decode((string) $response->getBody(), true) ?? [], 'errors', []) as $error) {
            $detail = Arr::get($error, 'detail');

            $errors->add('twoFactorToken', match ($detail) {
                'two_factor_required' => $this->translator->trans('ianm-twofactor.views.log_in.two_factor_required_message'),
                'two_factor_incorrect' => $this->translator->trans('ianm-twofactor.views.log_in.two_factor_incorrect_message'),
                default => $detail ?? $this->translator->trans('core.views.log_in.invalid_login_message'),
            });
        }

        return $errors;
    }

    protected function redirectToLogInPage(): RedirectResponse
    {
        return new RedirectResponse($this->url->to('forum')->route('maintenance.login'));
    }
}
