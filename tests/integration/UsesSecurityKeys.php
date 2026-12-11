<?php

/*
 * This file is part of ianm/twofactor.
 *
 * Copyright (c) 2023 IanM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace IanM\TwoFactor\Tests\integration;

use Carbon\Carbon;
use IanM\TwoFactor\Model\SecurityKey;
use Psr\Http\Message\ResponseInterface;

trait UsesSecurityKeys
{
    /**
     * @param int|null $twoFactorId the user's two_factor row, by default the one twoFactorRow() makes
     */
    protected function securityKeyRow(SoftwareAuthenticator $authenticator, int $userId, int $id, string $name = 'My key', ?int $twoFactorId = null): array
    {
        return [
            'id' => $id,
            'user_id' => $userId,
            'two_factor_id' => $twoFactorId ?? $userId,
            'name' => $name,
            'credential_id' => SoftwareAuthenticator::base64url($authenticator->credentialId),
            'credential_hash' => hash('sha256', $authenticator->credentialId),
            'public_key' => $authenticator->publicKeyPem(),
            'sign_count' => $authenticator->signCount,
            'created_at' => Carbon::now(),
        ];
    }

    /**
     * @return array<string, mixed>|null the publicKey options in a two_factor_required error
     */
    protected function assertionOptionsFrom(ResponseInterface $response): ?array
    {
        $data = json_decode((string) $response->getBody(), true);

        return $data['errors'][0]['meta']['securityKey']['publicKey'] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    protected function loginChallenge(string $identification = 'normal'): array
    {
        $response = $this->send($this->request('POST', '/api/token', [
            'json' => ['identification' => $identification, 'password' => 'too-obscure'],
        ]));

        $this->assertEquals(422, $response->getStatusCode());

        $options = $this->assertionOptionsFrom($response);
        $this->assertNotNull($options, 'The two_factor_required error carries security key options');

        return $options;
    }

    protected function securityKeyCount(int $userId): int
    {
        return SecurityKey::query()->where('user_id', $userId)->count();
    }
}
