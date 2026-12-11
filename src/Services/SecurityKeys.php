<?php

/*
 * This file is part of ianm/twofactor.
 *
 * Copyright (c) 2023 IanM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace IanM\TwoFactor\Services;

use Carbon\Carbon;
use Flarum\Foundation\Config;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use IanM\TwoFactor\Model\SecurityKey;
use IanM\TwoFactor\Model\TwoFactor;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use lbuchs\WebAuthn\Binary\ByteBuffer;
use lbuchs\WebAuthn\WebAuthn;
use lbuchs\WebAuthn\WebAuthnException;
use SodiumException;
use stdClass;

/**
 * A key's answer is sent in place of a code, as a JSON string (see isAssertion()).
 */
class SecurityKeys
{
    public const MAX_KEYS = 10;

    /**
     * Unanswered challenges kept per user and ceremony, so that issuing them
     * can't grow the cache without bound.
     */
    public const MAX_CHALLENGES = 5;

    protected const CHALLENGE_TTL = 300;

    protected const TIMEOUT_SECONDS = 120;

    public function __construct(
        protected Config $config,
        protected SettingsRepositoryInterface $settings,
        protected Repository $cache,
        protected ConnectionInterface $db
    ) {
    }

    /**
     * @return Collection<int, SecurityKey>
     */
    public function keysFor(User $user): Collection
    {
        return SecurityKey::query()->where('user_id', $user->id)->orderBy('id')->get();
    }

    /**
     * Call only once the user has shown a current second factor.
     *
     * @return array{publicKey: array<string, mixed>}
     */
    public function registrationOptions(User $user, TwoFactor $enrolment): array
    {
        $webAuthn = $this->webAuthn();

        $args = $webAuthn->getCreateArgs(
            $this->userHandle($user),
            $user->username,
            $user->display_name,
            self::TIMEOUT_SECONDS,
            'discouraged',
            'discouraged',
            null,
            $this->keysFor($user)->map(fn (SecurityKey $key) => $this->decode($key->credential_id))->all()
        );

        // The attestation statement isn't checked against any vendor's roots, so
        // asking for it would only add a privacy prompt in some browsers.
        $args->publicKey->attestation = 'none';
        unset($args->publicKey->extensions);

        $this->rememberChallenge($this->registerPurpose($enrolment), $user, $webAuthn->getChallenge()->getBinaryString());

        return ['publicKey' => $this->normalize($args->publicKey)];
    }

    /**
     * @param mixed $credential the browser's response: base64url clientDataJSON and attestationObject
     * @throws SecurityKeyException
     */
    public function register(User $user, TwoFactor $enrolment, string $name, mixed $credential): SecurityKey
    {
        $clientDataJSON = $this->decode(is_array($credential) ? ($credential['clientDataJSON'] ?? null) : null);
        $attestationObject = $this->decode(is_array($credential) ? ($credential['attestationObject'] ?? null) : null);

        if ($clientDataJSON === null || $attestationObject === null) {
            throw new SecurityKeyException('invalid_credential');
        }

        $challenge = $this->consumeChallenge($this->registerPurpose($enrolment), $user, $clientDataJSON, 'webauthn.create');

        try {
            $data = $this->webAuthn()->processCreate($clientDataJSON, $attestationObject, $challenge, false, true, false);
        } catch (WebAuthnException|SodiumException) {
            throw new SecurityKeyException('invalid_credential');
        }

        // The library accepts a key with an algorithm it doesn't know, without reading the key itself.
        if (! is_string($data->credentialPublicKey) || openssl_pkey_get_public($data->credentialPublicKey) === false) {
            throw new SecurityKeyException('invalid_credential');
        }

        $hash = SecurityKey::hashCredentialId($data->credentialId);

        try {
            return $this->db->transaction(function () use ($user, $enrolment, $name, $data, $hash) {
                // Holding the enrolment's row keeps 2FA from being turned off, and other
                // keys from being added, until this one is in.
                $current = TwoFactor::query()->whereKey($enrolment->id)->where('is_active', true)->lockForUpdate()->first();

                if (! $current || $current->secret !== $enrolment->secret) {
                    throw new SecurityKeyException('invalid_credential');
                }

                if (SecurityKey::query()->where('two_factor_id', $current->id)->count() >= self::MAX_KEYS) {
                    throw new SecurityKeyException('too_many');
                }

                if (SecurityKey::query()->where('credential_hash', $hash)->exists()) {
                    throw new SecurityKeyException('already_registered');
                }

                $key = new SecurityKey();
                $key->user_id = $user->id;
                $key->two_factor_id = $current->id;
                $key->name = $name;
                $key->credential_id = self::base64url($data->credentialId);
                $key->credential_hash = $hash;
                $key->public_key = $data->credentialPublicKey;
                $key->sign_count = (int) $data->signatureCounter;
                $key->created_at = Carbon::now();
                $key->save();

                return $key;
            });
        } catch (UniqueConstraintViolationException) {
            // A concurrent request added the same key first.
            throw new SecurityKeyException('already_registered');
        }
    }

    /**
     * @return array{publicKey: array<string, mixed>}|null null when the user has no keys
     */
    public function assertionOptions(User $user): ?array
    {
        $keys = $this->keysFor($user);

        if ($keys->isEmpty()) {
            return null;
        }

        $webAuthn = $this->webAuthn();

        $args = $webAuthn->getGetArgs(
            $keys->map(fn (SecurityKey $key) => $this->decode($key->credential_id))->all(),
            self::TIMEOUT_SECONDS,
            requireUserVerification: 'discouraged'
        );

        try {
            $this->rememberChallenge('assert', $user, $webAuthn->getChallenge()->getBinaryString());
        } catch (SecurityKeyException) {
            // Without a key prompt, a code still works.
            return null;
        }

        return ['publicKey' => $this->normalize($args->publicKey)];
    }

    public static function isAssertion(?string $value): bool
    {
        return is_string($value) && str_starts_with(ltrim($value), '{');
    }

    /**
     * A challenge that reaches the signature check is used up, whatever the result.
     */
    public function verify(User $user, string $assertion): bool
    {
        $data = json_decode($assertion, true);

        if (! is_array($data) || ($data['type'] ?? null) !== 'webauthn') {
            return false;
        }

        $rawId = $this->decode($data['id'] ?? null);
        $clientDataJSON = $this->decode($data['clientDataJSON'] ?? null);
        $authenticatorData = $this->decode($data['authenticatorData'] ?? null);
        $signature = $this->decode($data['signature'] ?? null);

        if ($rawId === null || $clientDataJSON === null || $authenticatorData === null || $signature === null) {
            return false;
        }

        /** @var SecurityKey|null $key */
        $key = SecurityKey::query()
            ->where('user_id', $user->id)
            ->where('credential_hash', SecurityKey::hashCredentialId($rawId))
            ->first();

        if (! $key) {
            return false;
        }

        try {
            $challenge = $this->consumeChallenge('assert', $user, $clientDataJSON, 'webauthn.get');

            $webAuthn = $this->webAuthn();
            $webAuthn->processGet($clientDataJSON, $authenticatorData, $signature, $key->public_key, $challenge, $key->sign_count, false, true);
        } catch (SecurityKeyException|WebAuthnException|SodiumException) {
            return false;
        }

        $query = SecurityKey::query()->whereKey($key->id);
        $counter = $webAuthn->getSignatureCounter();

        if ($counter !== null) {
            // Concurrent answers were all checked against the old counter: the
            // lower one must not overwrite a higher one saved in between.
            $query->where('sign_count', '<', $counter);

            if ($query->update(['sign_count' => $counter, 'last_used_at' => Carbon::now()]) === 0) {
                return false;
            }
        } else {
            $query->update(['last_used_at' => Carbon::now()]);
        }

        return true;
    }

    protected function webAuthn(): WebAuthn
    {
        return new WebAuthn($this->settings->get('forum_title') ?: $this->rpId(), $this->rpId());
    }

    protected function rpId(): string
    {
        return $this->config->url()->getHost();
    }

    /**
     * The library only checks that the origin's host ends with the RP ID.
     */
    protected function origin(): string
    {
        $url = $this->config->url();

        return $url->getScheme().'://'.$url->getHost().($url->getPort() ? ':'.$url->getPort() : '');
    }

    /**
     * Two forums on one host share an RP ID, and an authenticator keeps one
     * discoverable credential per RP ID and user handle.
     */
    protected function userHandle(User $user): string
    {
        return substr(hash('sha256', $this->config->url().'|'.$user->id, true), 0, 32);
    }

    /**
     * A registration challenge issued on a code from one 2FA enrolment and app
     * must not outlive either.
     */
    protected function registerPurpose(TwoFactor $enrolment): string
    {
        return 'register-'.$enrolment->id.'-'.substr(hash('sha256', (string) $enrolment->secret), 0, 16);
    }

    protected function rememberChallenge(string $purpose, User $user, string $challenge): void
    {
        $this->withChallenges($purpose, $user, function (array $challenges) use ($challenge) {
            $challenges[hash('sha256', $challenge)] = Carbon::now()->getTimestamp() + self::CHALLENGE_TTL;

            return array_slice($challenges, -self::MAX_CHALLENGES, null, true);
        });
    }

    /**
     * Each challenge works once, for the user and ceremony it was issued for.
     *
     * @throws SecurityKeyException
     */
    protected function consumeChallenge(string $purpose, User $user, string $clientDataJSON, string $type): string
    {
        $clientData = json_decode($clientDataJSON, true);

        if (! is_array($clientData) || ($clientData['type'] ?? null) !== $type || ($clientData['origin'] ?? null) !== $this->origin()) {
            throw new SecurityKeyException('invalid_credential');
        }

        $challenge = $this->decode($clientData['challenge'] ?? null);

        if ($challenge === null) {
            throw new SecurityKeyException('invalid_credential');
        }

        $hash = hash('sha256', $challenge);
        $found = false;

        $this->withChallenges($purpose, $user, function (array $challenges) use ($hash, &$found) {
            $found = isset($challenges[$hash]);
            unset($challenges[$hash]);

            return $challenges;
        });

        if (! $found) {
            throw new SecurityKeyException('invalid_credential');
        }

        return $challenge;
    }

    /**
     * Reads and rewrites a user's open challenges under a lock, so that two
     * requests can't both use one.
     *
     * @param callable(array<string, int>): array<string, int> $change
     * @throws SecurityKeyException
     */
    protected function withChallenges(string $purpose, User $user, callable $change): void
    {
        $key = "twofactor-webauthn:$purpose:$user->id";

        $update = function () use ($key, $change) {
            $now = Carbon::now()->getTimestamp();
            $challenges = array_filter((array) $this->cache->get($key, []), fn ($expires) => is_int($expires) && $expires > $now);
            $challenges = $change($challenges);

            if ($challenges) {
                $this->cache->put($key, $challenges, self::CHALLENGE_TTL);
            } else {
                $this->cache->forget($key);
            }
        };

        $store = $this->cache->getStore();

        if (! $store instanceof LockProvider) {
            $update();

            return;
        }

        $lock = $store->lock("$key:lock", 10);

        try {
            $lock->block(5);
            $update();
        } catch (LockTimeoutException) {
            throw new SecurityKeyException('invalid_credential');
        } finally {
            $lock->release();
        }
    }

    /**
     * Plain arrays with base64url binary values, without relying on the
     * library's static encoding switch.
     */
    protected function normalize(mixed $value): mixed
    {
        if ($value instanceof ByteBuffer) {
            return self::base64url($value->getBinaryString());
        }

        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }

        if (is_array($value)) {
            return array_map(fn ($item) => $this->normalize($item), $value);
        }

        return $value;
    }

    protected function decode(mixed $value): ?string
    {
        if (! is_string($value) || $value === '' || ! preg_match('/^[A-Za-z0-9_-]+$/', $value)) {
            return null;
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }

    public static function base64url(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }
}
