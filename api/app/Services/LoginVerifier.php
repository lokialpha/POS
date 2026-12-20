<?php

namespace App\Services;

use App\Support\LoginAssertion;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

class LoginVerifier
{
    /**
     * @return array{ok: bool, email: ?string, status: int}
     */
    public function verify(string $email, string $password): array
    {
        $audience = (string) config('login.audience');
        $secretKey = LoginAssertion::loadKey(config('login.request_private_file'));
        $publicKeys = LoginAssertion::loadPublicKeys(
            config('login.response_public_file'),
            config('login.response_public_previous_file'),
        );
        if (strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES || $publicKeys === []) {
            return $this->rejected();
        }

        $body = LoginAssertion::encode([
            'audience' => $audience,
            'email' => $email,
            'password' => $password,
        ]);
        $timestamp = (string) time();
        $nonce = LoginAssertion::nonce();
        $correlationId = LoginAssertion::nonce();
        $keyId = LoginAssertion::keyId(sodium_crypto_sign_publickey_from_secretkey($secretKey));
        $signature = LoginAssertion::sign($secretKey, $audience, $keyId, $timestamp, $nonce, $correlationId, $body);

        try {
            $response = Http::timeout(5)
                ->withHeaders([
                    'X-Pos-Audience' => $audience,
                    'X-Pos-Key-Id' => $keyId,
                    'X-Pos-Timestamp' => $timestamp,
                    'X-Pos-Nonce' => $nonce,
                    'X-Pos-Correlation-Id' => $correlationId,
                    'X-Pos-Signature' => $signature,
                    'Accept' => 'application/json',
                ])
                ->withBody($body, 'application/json')
                ->post(rtrim((string) config('login.service_url'), '/').'/api/internal/verify');
        } catch (\Throwable $exception) {
            Log::warning('Login service request failed.', [
                'exception' => $exception::class,
            ]);

            return $this->rejected();
        }

        return $this->consume($response, $correlationId, $audience);
    }

    /**
     * @return array{ok: bool, email: ?string, status: int}
     */
    public function consume(Response $response, string $expectedCorrelationId, string $expectedAudience): array
    {
        $publicKeys = LoginAssertion::loadPublicKeys(
            config('login.response_public_file'),
            config('login.response_public_previous_file'),
        );
        if ($publicKeys === [] || ! in_array($response->status(), [200, 401, 429], true)) {
            return $this->rejected();
        }

        if ((string) $response->header('X-Pos-Audience') !== $expectedAudience
            || (string) $response->header('X-Pos-Correlation-Id') !== $expectedCorrelationId) {
            return $this->rejected();
        }

        $payload = $response->body();
        $check = LoginAssertion::verify(
            $publicKeys,
            $expectedAudience,
            (string) $response->header('X-Pos-Key-Id'),
            (string) $response->header('X-Pos-Timestamp'),
            (string) $response->header('X-Pos-Nonce'),
            $expectedCorrelationId,
            $payload,
            (string) $response->header('X-Pos-Signature'),
        );
        if (! $check['ok']) {
            return $this->rejected();
        }

        $body = LoginAssertion::readBody($payload, $expectedAudience);
        if (($body['audience'] ?? null) !== $expectedAudience) {
            return $this->rejected();
        }

        if (! $this->storeNonce(LoginAssertion::nonceKey('response', (string) $response->header('X-Pos-Nonce')))) {
            return $this->rejected();
        }

        if ($response->status() === 429) {
            return ['ok' => false, 'email' => null, 'status' => 429];
        }

        if (! $body['ok'] || $body['email'] === null) {
            return $this->rejected();
        }

        return ['ok' => true, 'email' => $body['email'], 'status' => 200];
    }

    /**
     * @return array{ok: bool, email: ?string, status: int}
     */
    private function rejected(): array
    {
        return ['ok' => false, 'email' => null, 'status' => 401];
    }

    private function storeNonce(string $key): bool
    {
        $stored = Redis::set($key, '1', 'EX', 60, 'NX');

        return $stored === true || $stored === 'OK';
    }
}
