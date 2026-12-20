<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Support\LoginAssertion;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Redis;

class CredentialController extends Controller
{
    public function verify(Request $request): Response
    {
        $audience = (string) $request->header('X-Pos-Audience');
        $body = $request->getContent();
        $secretKey = LoginAssertion::loadKey(config('login.response_private_file'));
        $publicKeys = $this->requestKeys($audience);
        $check = strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES || $publicKeys === []
            ? ['ok' => false]
            : LoginAssertion::verify(
                $publicKeys,
                $audience,
                (string) $request->header('X-Pos-Key-Id'),
                (string) $request->header('X-Pos-Timestamp'),
                (string) $request->header('X-Pos-Nonce'),
                (string) $request->header('X-Pos-Correlation-Id'),
                $body,
                (string) $request->header('X-Pos-Signature'),
            );

        $correlationId = (string) $request->header('X-Pos-Correlation-Id');
        if (! ($check['ok'] ?? false)) {
            return $this->signed(false, null, $audience, $secretKey, $correlationId, 401);
        }

        $decoded = json_decode($body, true);
        if (! is_array($decoded) || ($decoded['audience'] ?? null) !== $audience) {
            return $this->signed(false, null, $audience, $secretKey, $correlationId, 401);
        }

        if (! $this->storeNonce(LoginAssertion::nonceKey('request', (string) $request->header('X-Pos-Nonce')))) {
            return $this->signed(false, null, $audience, $secretKey, $correlationId, 401);
        }

        $email = strtolower(trim((string) ($decoded['email'] ?? '')));
        $password = (string) ($decoded['password'] ?? '');
        // Consume the same five-attempt budget across both callers and all client addresses.
        $limitKey = 'login:'.hash('sha256', $email);
        if (RateLimiter::hit($limitKey, 60) > 5) {
            return $this->signed(false, null, $audience, $secretKey, $correlationId, 429);
        }

        DB::connection('pgsql_login')->beginTransaction();
        DB::connection('pgsql_login')->select('select set_config(?, ?, true)', ['app.login_email', $email]);
        $row = DB::connection('pgsql_login')->selectOne(
            'select user_id, password from user_credentials where lower(email) = ?',
            [$email],
        );
        DB::connection('pgsql_login')->commit();

        $matches = $row !== null && $email !== '' && $this->passwordMatches($password, $row->password);

        return $this->signed($matches, $matches ? $email : null, $audience, $secretKey, $correlationId, 200);
    }

    /**
     * @return list<string>
     */
    private function requestKeys(string $audience): array
    {
        if ($audience === LoginAssertion::AUDIENCE_TENANT) {
            return LoginAssertion::loadPublicKeys(
                config('login.request_tenant_public_file'),
                config('login.request_tenant_public_previous_file'),
            );
        }

        if ($audience === LoginAssertion::AUDIENCE_PLATFORM) {
            return LoginAssertion::loadPublicKeys(
                config('login.request_platform_public_file'),
                config('login.request_platform_public_previous_file'),
            );
        }

        return [];
    }

    private function passwordMatches(string $password, string $hash): bool
    {
        $driver = match (true) {
            str_starts_with($hash, '$argon2id$') => 'argon2id',
            str_starts_with($hash, '$argon2i$') => 'argon',
            default => 'bcrypt',
        };

        try {
            return Hash::driver($driver)->check($password, $hash);
        } catch (\RuntimeException) {
            return false;
        }
    }

    private function signed(
        bool $ok,
        ?string $email,
        string $audience,
        string $secretKey,
        string $correlationId,
        int $status,
    ): Response {
        $body = LoginAssertion::encode([
            'audience' => $audience,
            'email' => $email,
            'ok' => $ok,
        ]);
        if (strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES || ! in_array($audience, [LoginAssertion::AUDIENCE_TENANT, LoginAssertion::AUDIENCE_PLATFORM], true)) {
            return response($body, 401, ['Content-Type' => 'application/json']);
        }

        $timestamp = (string) time();
        $nonce = LoginAssertion::nonce();
        $keyId = LoginAssertion::keyId(sodium_crypto_sign_publickey_from_secretkey($secretKey));
        $signature = LoginAssertion::sign($secretKey, $audience, $keyId, $timestamp, $nonce, $correlationId, $body);

        return response($body, $status, [
            'Content-Type' => 'application/json',
            'X-Pos-Audience' => $audience,
            'X-Pos-Key-Id' => $keyId,
            'X-Pos-Timestamp' => $timestamp,
            'X-Pos-Nonce' => $nonce,
            'X-Pos-Correlation-Id' => $correlationId,
            'X-Pos-Signature' => $signature,
        ]);
    }

    private function storeNonce(string $key): bool
    {
        $stored = Redis::set($key, '1', 'EX', 60, 'NX');

        return $stored === true || $stored === 'OK';
    }
}
