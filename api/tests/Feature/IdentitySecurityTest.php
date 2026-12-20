<?php

namespace Tests\Feature;

use App\Auth\ContextAwareUserProvider;
use App\Services\LoginVerifier;
use App\Support\LoginAssertion;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\PostgresTestCase;

#[Group('tenant')]
class IdentitySecurityTest extends PostgresTestCase
{
    public function test_roles_ownership_and_credential_isolation(): void
    {
        $member = $this->seedMember('owner@example.test', 'correct-horse');

        $this->assertSame('app_tenant', DB::selectOne('select current_user as role')->role);
        $tenantRole = DB::selectOne("select rolbypassrls from pg_roles where rolname = 'app_tenant'");
        $this->assertFalse($tenantRole->rolbypassrls);

        $table = $this->migrator()->selectOne(<<<'SQL'
            select r.rolname, r.rolbypassrls, c.relrowsecurity, c.relforcerowsecurity
            from pg_class c
            join pg_roles r on r.oid = c.relowner
            where c.relname = 'tenants'
        SQL);
        $this->assertSame('app_migrator', $table->rolname);
        $this->assertTrue($table->rolbypassrls);
        $this->assertTrue($table->relrowsecurity);
        $this->assertTrue($table->relforcerowsecurity);

        try {
            DB::select('select user_id from user_credentials');
            $this->fail('app_tenant read user_credentials');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('permission denied', $exception->getMessage());
        }

        try {
            DB::connection('pgsql_platform')->select('select user_id from user_credentials');
            $this->fail('app_superadmin read user_credentials');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('permission denied', $exception->getMessage());
        }

        $login = DB::connection('pgsql_login');
        $login->beginTransaction();
        $login->select('select set_config(?, ?, true)', ['app.login_email', 'owner@example.test']);
        $row = $login->selectOne(
            'select user_id, password from user_credentials where lower(email) = ?',
            ['owner@example.test'],
        );
        $this->assertSame($member['user_id'], $row->user_id);
        $this->assertTrue(Hash::check('correct-horse', $row->password));
        $other = $login->selectOne(
            'select user_id from user_credentials where lower(email) = ?',
            ['missing@example.test'],
        );
        $this->assertNull($other);
        try {
            $login->select('select created_at from user_credentials');
            $this->fail('app_login read an ungranted column');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('permission denied', $exception->getMessage());
        }
        $login->commit();
    }

    public function test_missing_context_returns_no_rows_and_tenants_are_isolated(): void
    {
        $first = $this->seedMember('a@example.test', 'correct-horse');
        $second = $this->seedMember('b@example.test', 'correct-horse');
        $this->migrator()->insert(
            'insert into branches (tenant_id, name, code, status) values (?, ?, ?, ?)',
            [$first['tenant_id'], 'Other', 'other', 'active'],
        );

        DB::beginTransaction();
        $this->assertSame(0, DB::table('tenants')->count());
        DB::select("select set_config('app.tenant_id', '', true)");
        DB::select("select set_config('app.user_id', 'not-a-uuid', true)");
        $this->assertSame(0, DB::table('tenants')->count());
        $this->assertSame(0, DB::table('branches')->count());

        DB::select('select set_config(?, ?, true)', ['app.user_id', $first['user_id']]);
        DB::select('select set_config(?, ?, true)', ['app.tenant_id', $first['tenant_id']]);
        $this->assertSame(1, DB::table('tenants')->count());
        $this->assertSame(2, DB::table('branches')->count());

        DB::select('select set_config(?, ?, true)', ['app.branch_id', $first['branch_id']]);
        $codes = DB::table('branches')->pluck('code')->all();
        $this->assertSame(['main'], $codes);

        DB::select('select set_config(?, ?, true)', ['app.tenant_id', $second['tenant_id']]);
        DB::select("select set_config('app.branch_id', '', true)");
        $this->assertSame([$second['tenant_id']], DB::table('tenants')->pluck('id')->all());
        DB::rollBack();

        $after = DB::selectOne("select current_setting('app.tenant_id', true) as value")->value;
        $this->assertTrue($after === null || $after === '');
    }

    public function test_branch_user_cannot_create_a_tenant_wide_membership(): void
    {
        $member = $this->seedMember('branch@example.test', 'correct-horse', true);
        $otherUser = $this->migrator()->selectOne(
            'insert into users (name, status) values (?, ?) returning id',
            ['Other', 'active'],
        )->id;

        DB::beginTransaction();
        DB::select('select set_config(?, ?, true)', ['app.user_id', $member['user_id']]);
        DB::select('select set_config(?, ?, true)', ['app.tenant_id', $member['tenant_id']]);
        DB::select('select set_config(?, ?, true)', ['app.branch_id', $member['branch_id']]);

        try {
            DB::insert(
                'insert into memberships (tenant_id, user_id, role_id, branch_id, status) values (?, ?, ?, null, ?)',
                [$member['tenant_id'], $otherUser, $member['role_id'], 'active'],
            );
            $this->fail('branch membership insert was accepted');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('row-level security', $exception->getMessage());
        }
        DB::rollBack();
    }

    public function test_exception_rollback_clears_tenant_context(): void
    {
        $member = $this->seedMember('rollback@example.test', 'correct-horse');

        try {
            DB::beginTransaction();
            DB::select('select set_config(?, ?, true)', ['app.tenant_id', $member['tenant_id']]);
            throw new RuntimeException('stop');
        } catch (RuntimeException) {
            DB::rollBack();
        }

        $value = DB::selectOne("select current_setting('app.tenant_id', true) as value")->value;
        $this->assertTrue($value === null || $value === '');
        $this->assertSame(0, DB::table('tenants')->count());
    }

    public function test_user_provider_requires_transaction_context(): void
    {
        $member = $this->seedMember('provider@example.test', 'correct-horse');
        $provider = new ContextAwareUserProvider(app('hash'), \App\Models\User::class);

        try {
            $provider->retrieveById($member['user_id']);
            $this->fail('user resolved outside a transaction');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('transaction', $exception->getMessage());
        }

        DB::beginTransaction();
        DB::select('select set_config(?, ?, true)', ['app.user_id', $member['user_id']]);
        $user = $provider->retrieveById($member['user_id']);
        $this->assertSame($member['user_id'], $user->id);
        DB::rollBack();
    }

    public function test_login_accepts_bcrypt_and_argon2id_and_hides_hashes(): void
    {
        $this->seedMember('bcrypt@example.test', 'correct-horse', false, 'bcrypt');
        $this->seedMember('argon@example.test', 'correct-horse', false, 'argon2id');

        foreach (['bcrypt@example.test', 'argon@example.test'] as $email) {
            $response = $this->loginRequest($email, 'correct-horse');
            $response->assertOk();
            $cookie = $response->getCookie((string) config('session.cookie'), false);
            $this->assertNotNull($cookie);
            $this->assertSame('pos_session', $cookie->getName());
            $this->assertTrue($cookie->isHttpOnly());
            $this->assertFalse($cookie->isSecure());
            $this->assertSame('lax', strtolower((string) $cookie->getSameSite()));
            $this->assertTrue((bool) config('session.encrypt'));
            $body = $response->getContent();
            $this->assertStringNotContainsString('correct-horse', $body);
            $this->assertStringNotContainsString('$2y$', $body);
            $this->assertStringNotContainsString('$argon2', $body);

            $sessionId = $response->getCookie((string) config('session.cookie'))->getValue();
            $payload = (string) app('session')->driver()->getHandler()->read($sessionId);
            $this->assertStringNotContainsString('correct-horse', $payload);
            $this->assertStringNotContainsString('$2y$', $payload);
            $this->assertStringNotContainsString('$argon2', $payload);
            $raw = \Illuminate\Support\Facades\Redis::connection(config('session.connection') ?: 'default')
                ->get(config('session.prefix').$sessionId);
            $this->assertIsString($raw);
            $this->assertStringNotContainsString((string) $response->json('user.id'), $raw);
            $this->assertNotSame($sessionId, $response->json('user.id'));
            $payload = str_starts_with($raw, 's:') ? unserialize($raw) : $raw;
            app('encrypter')->decrypt($payload);
            $platformKey = trim((string) file_get_contents('/run/secrets/platform_app_key'));
            $this->assertNotSame($platformKey, trim((string) file_get_contents('/run/secrets/tenant_app_key')));
            $platformEncrypter = new \Illuminate\Encryption\Encrypter(
                base64_decode(substr($platformKey, 7), true),
                (string) config('app.cipher'),
            );
            try {
                $platformEncrypter->decrypt($payload);
                $this->fail('platform key opened a tenant session');
            } catch (\Illuminate\Contracts\Encryption\DecryptException) {
                $this->assertTrue(true);
            }
            $again = $this->withSessionCookie($response)->loginRequest($email, 'correct-horse');
            $again->assertOk();
            $rotated = $again->getCookie((string) config('session.cookie'))->getValue();
            $this->assertSame('', app('session')->driver()->getHandler()->read($sessionId));
            $this->assertNotSame($sessionId, $rotated);
            $this->assertSame('json', config('session.serialization'));
        }
    }

    public function test_unknown_email_and_bad_password_match_and_do_not_authenticate(): void
    {
        $this->seedMember('known@example.test', 'correct-horse');
        $unknown = $this->loginRequest('missing@example.test', 'correct-horse');
        $bad = $this->loginRequest('known@example.test', 'wrong-password');

        $unknown->assertStatus(401);
        $bad->assertStatus(401);
        $this->assertSame($unknown->json(), $bad->json());

        $follow = $this->withSessionCookie($bad)->getJson('/api/v1/me');
        $follow->assertStatus(401);
    }

    public function test_login_service_rate_limit_replay_and_expiry(): void
    {
        $this->seedMember('limit@example.test', 'correct-horse');
        $email = 'limit-'.bin2hex(random_bytes(4)).'@example.test';

        $statuses = [];
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.($attempt + 1)]);
            $statuses[] = $this->loginRequest($attempt % 2 ? strtoupper($email) : $email, 'wrong-password')->status();
        }
        $this->assertSame([401, 401, 401, 401, 401, 429], $statuses);

        $body = LoginAssertion::encode([
            'audience' => LoginAssertion::AUDIENCE_TENANT,
            'client_ip' => '203.0.113.10',
            'email' => 'limit@example.test',
            'password' => 'correct-horse',
        ]);
        $timestamp = (string) time();
        $nonce = LoginAssertion::nonce();
        $correlationId = LoginAssertion::nonce();
        $headers = $this->signedHeaders($body, $timestamp, $nonce, $correlationId);
        $url = rtrim((string) env('LOGIN_SERVICE_URL'), '/').'/api/internal/verify';
        $first = Http::withHeaders($headers)->withBody($body, 'application/json')->post($url);
        $second = Http::withHeaders($headers)->withBody($body, 'application/json')->post($url);
        $this->assertTrue($first->json('ok'));
        $this->assertSame('limit@example.test', $first->json('email'));
        $this->assertArrayNotHasKey('user_id', $first->json());
        $this->assertFalse($second->json('ok'));
        $this->assertFalse($first->hasHeader('Set-Cookie'));
        $this->assertStringNotContainsString('$2y$', $first->body());
        $this->assertStringNotContainsString('$argon2', $first->body());

        $expiredTimestamp = (string) (time() - 120);
        $expiredNonce = LoginAssertion::nonce();
        $expired = Http::withHeaders($this->signedHeaders($body, $expiredTimestamp, $expiredNonce, $correlationId))
            ->withBody($body, 'application/json')->post($url);
        $this->assertFalse($expired->json('ok'));

        $verifier = app(LoginVerifier::class);
        $freshTimestamp = (string) time();
        $freshNonce = LoginAssertion::nonce();
        $freshCorrelation = LoginAssertion::nonce();
        $fresh = Http::withHeaders($this->signedHeaders($body, $freshTimestamp, $freshNonce, $freshCorrelation))
            ->withBody($body, 'application/json')->post($url);
        $signed = $this->clientResponse($fresh);
        $this->assertFalse($verifier->consume($signed, 'not-the-correlation', LoginAssertion::AUDIENCE_TENANT)['ok']);
        $this->assertTrue($verifier->consume($signed, $freshCorrelation, LoginAssertion::AUDIENCE_TENANT)['ok']);
        $this->assertFalse($verifier->consume($signed, $freshCorrelation, LoginAssertion::AUDIENCE_TENANT)['ok']);
        $this->assertFalse($verifier->consume($signed, $freshCorrelation, LoginAssertion::AUDIENCE_PLATFORM)['ok']);

        $tamperedBody = json_encode(['ok' => true, 'user_id' => $this->uuid()], JSON_THROW_ON_ERROR);
        $tampered = new ClientResponse(new \GuzzleHttp\Psr7\Response(200, [
            'X-Pos-Timestamp' => (string) time(),
            'X-Pos-Nonce' => LoginAssertion::nonce(),
            'X-Pos-Correlation-Id' => $freshCorrelation,
            'X-Pos-Signature' => $fresh->header('X-Pos-Signature'),
        ], $tamperedBody));
        $this->assertFalse($verifier->consume($tampered, $freshCorrelation, LoginAssertion::AUDIENCE_TENANT)['ok']);
    }

    /**
     * @return array<string, string>
     */
    private function signedHeaders(string $body, string $timestamp, string $nonce, string $correlationId): array
    {
        $secret = LoginAssertion::loadKey((string) config('login.request_private_file'));
        $keyId = LoginAssertion::keyId(sodium_crypto_sign_publickey_from_secretkey($secret));

        return [
            'X-Pos-Audience' => LoginAssertion::AUDIENCE_TENANT,
            'X-Pos-Key-Id' => $keyId,
            'X-Pos-Timestamp' => $timestamp,
            'X-Pos-Nonce' => $nonce,
            'X-Pos-Correlation-Id' => $correlationId,
            'X-Pos-Signature' => LoginAssertion::sign(
                $secret,
                LoginAssertion::AUDIENCE_TENANT,
                $keyId,
                $timestamp,
                $nonce,
                $correlationId,
                $body,
            ),
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ];
    }

    public function test_session_logout_and_redis_revocation(): void
    {
        $email = 'session-'.bin2hex(random_bytes(4)).'@example.test';
        $this->seedMember($email, 'correct-horse');
        $login = $this->loginRequest($email, 'correct-horse');
        $login->assertOk();
        $sessionId = $login->getCookie((string) config('session.cookie'))->getValue();
        $this->assertNotSame('', $sessionId);

        $me = $this->withSessionCookie($login)->getJson('/api/v1/me');
        $me->assertOk();
        $me->assertJsonPath('user.name', 'Member');
        $this->assertNotEmpty($me->json('tenant_id'));

        app('session')->driver()->getHandler()->destroy($sessionId);
        app('session')->driver()->flush();
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $revoked = $this->withSessionCookie($login)->getJson('/api/v1/me');
        $revoked->assertStatus(401);

        $this->unencryptedCookies = [];
        $this->defaultCookies = [];
        $again = $this->loginRequest($email, 'correct-horse');
        $again->assertOk();
        $platform = new \Redis;
        $platform->connect('redis', 6379);
        $platform->auth(['platform', trim((string) file_get_contents('/run/secrets/redis_platform_password'))]);
        $platform->set('pos:platform:session:isolation-canary', 'platform-session');
        $logout = $this->withSessionCookie($again)->postJson('/api/v1/logout');
        $logout->assertOk();
        $this->assertSame('platform-session', $platform->get('pos:platform:session:isolation-canary'));
        $platform->del('pos:platform:session:isolation-canary');
        app('session')->driver()->flush();
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $after = $this->withSessionCookie($again)->getJson('/api/v1/me');
        $after->assertStatus(401);
    }

    public function test_multiple_memberships_and_branch_visibility(): void
    {
        $left = $this->seedMember('multi@example.test', 'correct-horse');
        $rightTenant = $this->migrator()->selectOne(
            'insert into tenants (name, slug, status) values (?, ?, ?) returning id',
            ['Right', 'right-'.substr(sha1('multi'), 0, 8), 'active'],
        )->id;
        $rightBranch = $this->migrator()->selectOne(
            'insert into branches (tenant_id, name, code, status) values (?, ?, ?, ?) returning id',
            [$rightTenant, 'Right', 'right', 'active'],
        )->id;
        $rightRole = $this->migrator()->selectOne(
            'insert into roles (tenant_id, key, name) values (?, ?, ?) returning id',
            [$rightTenant, 'staff', 'Staff'],
        )->id;
        $rightMembership = $this->migrator()->selectOne(
            'insert into memberships (tenant_id, user_id, role_id, branch_id, status) values (?, ?, ?, ?, ?) returning id',
            [$rightTenant, $left['user_id'], $rightRole, $rightBranch, 'active'],
        )->id;

        $login = $this->loginRequest('multi@example.test', 'correct-horse');
        $login->assertOk();
        $login->assertJsonPath('membership_selected', false);
        $this->assertCount(2, $login->json('memberships'));

        $this->withSessionCookie($login);
        $selected = $this->postJson('/api/v1/membership', [
            'membership_id' => $rightMembership,
            'tenant_id' => $left['tenant_id'],
        ]);
        $selected->assertOk();
        $selected->assertJsonPath('tenant_id', $rightTenant);

        $branches = $this->getJson('/api/v1/branches');
        $branches->assertOk();
        $this->assertSame(['right'], array_column($branches->json('branches'), 'code'));

        $foreign = $this->postJson('/api/v1/membership', [
            'membership_id' => $this->uuid(),
        ]);
        $foreign->assertStatus(403);
    }

    private function clientResponse(\Illuminate\Http\Client\Response $response): ClientResponse
    {
        return $response;
    }
}
