<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Ed25519 login assertion.
 *
 * Request signatures use a caller-specific private key. The login service
 * verifies them with that caller's public key. Response signatures use the
 * login service's private key. Callers verify them with the response public key.
 *
 * The signed success body carries the authenticated email and audience.
 * It does not carry a user id. A compromised login service can still claim
 * that an arbitrary email authenticated; the signature does not remove that.
 */
final class LoginAssertion
{
    public const TTL_SECONDS = 30;

    public const AUDIENCE_TENANT = 'tenant';

    public const AUDIENCE_PLATFORM = 'platform';

    public static function nonce(): string
    {
        return Str::lower(Str::random(32));
    }

    public static function keyId(string $publicKey): string
    {
        return substr(hash('sha256', $publicKey), 0, 16);
    }

    public static function encode(array $payload): string
    {
        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public static function canonical(
        string $audience,
        string $keyId,
        string $timestamp,
        string $nonce,
        string $correlationId,
        string $body,
    ): string {
        return $audience."\n".$keyId."\n".$timestamp."\n".$nonce."\n".$correlationId."\n".hash('sha256', $body);
    }

    public static function sign(
        string $secretKey,
        string $audience,
        string $keyId,
        string $timestamp,
        string $nonce,
        string $correlationId,
        string $body,
    ): string {
        $signature = sodium_crypto_sign_detached(
            self::canonical($audience, $keyId, $timestamp, $nonce, $correlationId, $body),
            $secretKey,
        );

        return base64_encode($signature);
    }

    /**
     * @param  list<string>  $publicKeys
     * @return array{ok: bool, reason: string}
     */
    public static function verify(
        array $publicKeys,
        string $audience,
        string $keyId,
        string $timestamp,
        string $nonce,
        string $correlationId,
        string $body,
        string $signature,
    ): array {
        if (! in_array($audience, [self::AUDIENCE_TENANT, self::AUDIENCE_PLATFORM], true)) {
            return ['ok' => false, 'reason' => 'audience'];
        }

        if ($keyId === '' || $timestamp === '' || $nonce === '' || $correlationId === '' || $signature === '') {
            return ['ok' => false, 'reason' => 'missing'];
        }

        if (! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > self::TTL_SECONDS) {
            return ['ok' => false, 'reason' => 'expired'];
        }

        $rawSignature = base64_decode($signature, true);
        if (! is_string($rawSignature) || strlen($rawSignature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return ['ok' => false, 'reason' => 'malformed'];
        }

        $publicKey = null;
        foreach ($publicKeys as $candidate) {
            if (strlen($candidate) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES && hash_equals(self::keyId($candidate), $keyId)) {
                $publicKey = $candidate;
                break;
            }
        }

        if ($publicKey === null) {
            return ['ok' => false, 'reason' => 'kid'];
        }

        $valid = sodium_crypto_sign_verify_detached(
            $rawSignature,
            self::canonical($audience, $keyId, $timestamp, $nonce, $correlationId, $body),
            $publicKey,
        );

        return $valid
            ? ['ok' => true, 'reason' => 'ok']
            : ['ok' => false, 'reason' => 'signature'];
    }

    /**
     * @return array{ok: bool, email: ?string, audience: ?string}
     */
    public static function readBody(string $body, string $expectedAudience): array
    {
        $decoded = json_decode($body, true);
        if (! is_array($decoded)) {
            return ['ok' => false, 'email' => null, 'audience' => null];
        }

        $audience = $decoded['audience'] ?? null;
        $email = $decoded['email'] ?? null;
        $ok = ($decoded['ok'] ?? false) === true
            && $audience === $expectedAudience
            && is_string($email)
            && $email !== ''
            && $email === strtolower(trim($email))
            && ! str_contains($email, "\n");

        return [
            'ok' => $ok,
            'email' => $ok ? $email : null,
            'audience' => is_string($audience) ? $audience : null,
        ];
    }

    public static function nonceKey(string $side, string $nonce): string
    {
        return 'pos:login:nonce:'.$side.':'.$nonce;
    }

    /**
     * @return list<string>
     */
    public static function loadPublicKeys(?string $currentFile, ?string $previousFile = null): array
    {
        $keys = [];
        foreach ([$currentFile, $previousFile] as $file) {
            $decoded = self::loadKey($file);
            if ($decoded !== '') {
                $keys[] = $decoded;
            }
        }

        return $keys;
    }

    public static function loadKey(?string $file): string
    {
        $encoded = Secret::read($file);
        if ($encoded === '') {
            return '';
        }

        $decoded = base64_decode($encoded, true);

        return is_string($decoded) ? $decoded : '';
    }
}
