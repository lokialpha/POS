<?php

namespace Tests\Unit;

use App\Support\LoginAssertion;
use PHPUnit\Framework\TestCase;

class LoginAssertionTest extends TestCase
{
    public function test_current_key_verifies_and_previous_key_rotates_independently(): void
    {
        [$secret, $public] = $this->pair();
        [$previousSecret, $previousPublic] = $this->pair();
        $body = LoginAssertion::encode([
            'audience' => LoginAssertion::AUDIENCE_TENANT,
            'email' => 'person@example.test',
            'ok' => true,
        ]);
        $signed = $this->sign($secret, $public, LoginAssertion::AUDIENCE_TENANT, $body);

        $current = LoginAssertion::verify(
            [$public],
            LoginAssertion::AUDIENCE_TENANT,
            $signed['kid'],
            $signed['timestamp'],
            $signed['nonce'],
            $signed['correlation'],
            $body,
            $signed['signature'],
        );
        $this->assertTrue($current['ok']);

        $malformed = LoginAssertion::verify(
            ['short'], LoginAssertion::AUDIENCE_TENANT, LoginAssertion::keyId('short'),
            $signed['timestamp'], $signed['nonce'], $signed['correlation'], $body, $signed['signature'],
        );
        $this->assertFalse($malformed['ok']);

        $old = $this->sign($previousSecret, $previousPublic, LoginAssertion::AUDIENCE_TENANT, $body);
        $rotated = LoginAssertion::verify(
            [$public, $previousPublic],
            LoginAssertion::AUDIENCE_TENANT,
            $old['kid'],
            $old['timestamp'],
            $old['nonce'],
            $old['correlation'],
            $body,
            $old['signature'],
        );
        $this->assertTrue($rotated['ok']);

        $removed = LoginAssertion::verify(
            [$public],
            LoginAssertion::AUDIENCE_TENANT,
            $old['kid'],
            $old['timestamp'],
            $old['nonce'],
            $old['correlation'],
            $body,
            $old['signature'],
        );
        $this->assertSame('kid', $removed['reason']);
    }

    public function test_rejects_bad_signature_audience_timestamp_and_body(): void
    {
        [$secret, $public] = $this->pair();
        [$otherSecret] = $this->pair();
        $body = LoginAssertion::encode([
            'audience' => LoginAssertion::AUDIENCE_TENANT,
            'email' => 'person@example.test',
            'ok' => true,
        ]);
        $signed = $this->sign($secret, $public, LoginAssertion::AUDIENCE_TENANT, $body);

        $wrongKey = LoginAssertion::verify(
            [$public],
            LoginAssertion::AUDIENCE_TENANT,
            $signed['kid'],
            $signed['timestamp'],
            $signed['nonce'],
            $signed['correlation'],
            $body,
            LoginAssertion::sign($otherSecret, LoginAssertion::AUDIENCE_TENANT, $signed['kid'], $signed['timestamp'], $signed['nonce'], $signed['correlation'], $body),
        );
        $this->assertSame('signature', $wrongKey['reason']);

        $wrongAudience = LoginAssertion::verify(
            [$public],
            LoginAssertion::AUDIENCE_PLATFORM,
            $signed['kid'],
            $signed['timestamp'],
            $signed['nonce'],
            $signed['correlation'],
            $body,
            $signed['signature'],
        );
        $this->assertFalse($wrongAudience['ok']);

        $expired = LoginAssertion::verify(
            [$public],
            LoginAssertion::AUDIENCE_TENANT,
            $signed['kid'],
            (string) (time() - 120),
            $signed['nonce'],
            $signed['correlation'],
            $body,
            $signed['signature'],
        );
        $this->assertSame('expired', $expired['reason']);

        $invalidTimestamp = LoginAssertion::verify(
            [$public],
            LoginAssertion::AUDIENCE_TENANT,
            $signed['kid'],
            'not-a-timestamp',
            $signed['nonce'],
            $signed['correlation'],
            $body,
            $signed['signature'],
        );
        $this->assertSame('expired', $invalidTimestamp['reason']);

        $tampered = LoginAssertion::verify(
            [$public],
            LoginAssertion::AUDIENCE_TENANT,
            $signed['kid'],
            $signed['timestamp'],
            $signed['nonce'],
            $signed['correlation'],
            $body.' ',
            $signed['signature'],
        );
        $this->assertSame('signature', $tampered['reason']);

        $malformed = LoginAssertion::verify(
            [$public],
            LoginAssertion::AUDIENCE_TENANT,
            $signed['kid'],
            $signed['timestamp'],
            $signed['nonce'],
            $signed['correlation'],
            $body,
            'not-base64',
        );
        $this->assertSame('malformed', $malformed['reason']);

        $missing = LoginAssertion::verify(
            [],
            LoginAssertion::AUDIENCE_TENANT,
            $signed['kid'],
            $signed['timestamp'],
            $signed['nonce'],
            $signed['correlation'],
            $body,
            $signed['signature'],
        );
        $this->assertSame('kid', $missing['reason']);
    }

    public function test_read_body_uses_email_and_ignores_user_id(): void
    {
        $body = LoginAssertion::encode([
            'audience' => LoginAssertion::AUDIENCE_TENANT,
            'email' => 'person@example.test',
            'ok' => true,
            'user_id' => '11111111-1111-7111-8111-111111111111',
        ]);
        $parsed = LoginAssertion::readBody($body, LoginAssertion::AUDIENCE_TENANT);

        $this->assertTrue($parsed['ok']);
        $this->assertSame('person@example.test', $parsed['email']);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function pair(): array
    {
        $pair = sodium_crypto_sign_keypair();

        return [
            sodium_crypto_sign_secretkey($pair),
            sodium_crypto_sign_publickey($pair),
        ];
    }

    /**
     * @return array{kid: string, timestamp: string, nonce: string, correlation: string, signature: string}
     */
    private function sign(string $secret, string $public, string $audience, string $body): array
    {
        $timestamp = (string) time();
        $nonce = LoginAssertion::nonce();
        $correlation = LoginAssertion::nonce();
        $kid = LoginAssertion::keyId($public);

        return [
            'kid' => $kid,
            'timestamp' => $timestamp,
            'nonce' => $nonce,
            'correlation' => $correlation,
            'signature' => LoginAssertion::sign($secret, $audience, $kid, $timestamp, $nonce, $correlation, $body),
        ];
    }
}
