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

use OpenSSLAsymmetricKey;

/**
 * A security key in software: makes the responses a browser would send for
 * navigator.credentials.create() and get(), with "none" attestation.
 */
class SoftwareAuthenticator
{
    public string $credentialId;

    public int $signCount = 0;

    protected OpenSSLAsymmetricKey $key;

    protected string $edKeyPair;

    /**
     * @param 'es256'|'ed25519' $algorithm
     */
    public function __construct(public string $rpId = 'localhost', public string $origin = 'http://localhost', public string $algorithm = 'es256')
    {
        $this->credentialId = random_bytes(32);

        if ($algorithm === 'ed25519') {
            $this->edKeyPair = sodium_crypto_sign_keypair();
        } else {
            $this->key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        }
    }

    public function publicKeyPem(): string
    {
        if ($this->algorithm === 'ed25519') {
            // SubjectPublicKeyInfo for Ed25519 is a fixed prefix and the 32-byte key.
            $der = hex2bin('302a300506032b6570032100').sodium_crypto_sign_publickey($this->edKeyPair);

            return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";
        }

        return openssl_pkey_get_details($this->key)['key'];
    }

    /**
     * @param array<string, mixed> $options the publicKey options the server sent
     * @return array{clientDataJSON: string, attestationObject: string}
     */
    public function create(array $options, ?string $origin = null): array
    {
        $clientDataJSON = $this->clientData('webauthn.create', $options['challenge'], $origin);

        $details = openssl_pkey_get_details($this->key)['ec'];

        $coseKey = self::cborMap([
            [1, 2],           // kty: EC2
            [3, -7],          // alg: ES256
            [-1, 1],          // crv: P-256
            [-2, self::cborBytes(str_pad($details['x'], 32, "\0", STR_PAD_LEFT))],
            [-3, self::cborBytes(str_pad($details['y'], 32, "\0", STR_PAD_LEFT))],
        ]);

        $authData = hash('sha256', $this->rpId, true)
            .chr(0x01 | 0x40) // user present, attested credential data
            .pack('N', $this->signCount)
            .str_repeat("\0", 16) // AAGUID
            .pack('n', strlen($this->credentialId))
            .$this->credentialId
            .$coseKey;

        $attestationObject = self::cborMap([
            [self::cborText('fmt'), self::cborText('none')],
            [self::cborText('attStmt'), self::cborMap([])],
            [self::cborText('authData'), self::cborBytes($authData)],
        ]);

        return [
            'clientDataJSON' => self::base64url($clientDataJSON),
            'attestationObject' => self::base64url($attestationObject),
        ];
    }

    /**
     * @param array<string, mixed> $options the publicKey options the server sent
     */
    public function get(array $options, ?string $origin = null, ?string $rpId = null, bool $userPresent = true): string
    {
        $clientDataJSON = $this->clientData('webauthn.get', $options['challenge'], $origin);

        $this->signCount++;

        $authData = hash('sha256', $rpId ?? $this->rpId, true)
            .chr($userPresent ? 0x01 : 0x00)
            .pack('N', $this->signCount);

        $signed = $authData.hash('sha256', $clientDataJSON, true);

        if ($this->algorithm === 'ed25519') {
            $signature = sodium_crypto_sign_detached($signed, sodium_crypto_sign_secretkey($this->edKeyPair));
        } else {
            openssl_sign($signed, $signature, $this->key, OPENSSL_ALGO_SHA256);
        }

        return json_encode([
            'type' => 'webauthn',
            'id' => self::base64url($this->credentialId),
            'clientDataJSON' => self::base64url($clientDataJSON),
            'authenticatorData' => self::base64url($authData),
            'signature' => self::base64url($signature),
        ]);
    }

    protected function clientData(string $type, string $challenge, ?string $origin): string
    {
        return json_encode([
            'type' => $type,
            'challenge' => $challenge,
            'origin' => $origin ?? $this->origin,
            'crossOrigin' => false,
        ], JSON_UNESCAPED_SLASHES);
    }

    public static function base64url(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    protected static function cborHead(int $major, int $value): string
    {
        if ($value < 24) {
            return chr(($major << 5) | $value);
        }

        if ($value < 256) {
            return chr(($major << 5) | 24).chr($value);
        }

        return chr(($major << 5) | 25).pack('n', $value);
    }

    protected static function cborInt(int $value): string
    {
        return $value >= 0 ? self::cborHead(0, $value) : self::cborHead(1, -1 - $value);
    }

    protected static function cborBytes(string $value): string
    {
        return self::cborHead(2, strlen($value)).$value;
    }

    protected static function cborText(string $value): string
    {
        return self::cborHead(3, strlen($value)).$value;
    }

    /**
     * @param array<array{0: int|string, 1: int|string}> $pairs already-encoded values, or ints
     */
    protected static function cborMap(array $pairs): string
    {
        $encoded = self::cborHead(5, count($pairs));

        foreach ($pairs as [$key, $value]) {
            $encoded .= (is_int($key) ? self::cborInt($key) : $key).(is_int($value) ? self::cborInt($value) : $value);
        }

        return $encoded;
    }
}
