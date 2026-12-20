<?php

namespace Tests;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use RuntimeException;

abstract class PostgresTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['pgsql', 'pgsql_migrator', 'pgsql_login', 'pgsql_platform'] as $name) {
            $database = DB::connection($name)->selectOne('select current_database() as name')->name;
            if ($database !== 'pos_test') {
                throw new RuntimeException('Refusing PostgreSQL tests on '.$name.' against '.$database);
            }
        }

        $this->migrator()->statement(<<<'SQL'
            TRUNCATE TABLE
                platform_audit_events,
                platform_admins,
                memberships,
                role_permissions,
                permissions,
                roles,
                user_emails,
                user_credentials,
                users,
                branches,
                tenants
            CASCADE
        SQL);
    }

    protected function migrator(): Connection
    {
        return DB::connection('pgsql_migrator');
    }

    protected function uuid(): string
    {
        return $this->migrator()->selectOne('select uuidv7() as id')->id;
    }

    /**
     * @return array{user_id: string, tenant_id: string, branch_id: string, membership_id: string, role_id: string}
     */
    protected function seedMember(string $email, string $password, bool $branchScoped = false, string $algorithm = 'bcrypt'): array
    {
        $tenantId = $this->migrator()->selectOne(
            'insert into tenants (name, slug, status) values (?, ?, ?) returning id',
            ['Tenant '.$email, 'tenant-'.substr(sha1($email), 0, 12), 'active'],
        )->id;
        $branchId = $this->migrator()->selectOne(
            'insert into branches (tenant_id, name, code, status) values (?, ?, ?, ?) returning id',
            [$tenantId, 'Main', 'main', 'active'],
        )->id;
        $roleId = $this->migrator()->selectOne(
            'insert into roles (tenant_id, key, name) values (?, ?, ?) returning id',
            [$tenantId, 'staff', 'Staff'],
        )->id;
        $userId = $this->migrator()->selectOne(
            'insert into users (name, status) values (?, ?) returning id',
            ['Member', 'active'],
        )->id;
        $hash = $algorithm === 'argon2id'
            ? \Illuminate\Support\Facades\Hash::driver('argon2id')->make($password)
            : \Illuminate\Support\Facades\Hash::make($password);
        $this->migrator()->insert(
            'insert into user_credentials (user_id, email, password) values (?, ?, ?)',
            [$userId, strtolower($email), $hash],
        );
        $this->migrator()->insert(
            'insert into user_emails (user_id, email) values (?, ?)',
            [$userId, strtolower($email)],
        );
        $membershipId = $this->migrator()->selectOne(
            'insert into memberships (tenant_id, user_id, role_id, branch_id, status) values (?, ?, ?, ?, ?) returning id',
            [$tenantId, $userId, $roleId, $branchScoped ? $branchId : null, 'active'],
        )->id;

        return [
            'user_id' => $userId,
            'tenant_id' => $tenantId,
            'branch_id' => $branchId,
            'membership_id' => $membershipId,
            'role_id' => $roleId,
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function browserHeaders(): array
    {
        $origin = env('TEST_ROUTES') === 'platform' ? 'http://127.0.0.1:3100' : 'http://127.0.0.1:3101';

        return [
            'Origin' => $origin,
            'Referer' => $origin.'/',
            'Accept' => 'application/json',
        ];
    }

    protected function loginRequest(string $email, string $password): TestResponse
    {
        return $this->withCredentials()
            ->withHeaders($this->browserHeaders())
            ->postJson('/api/v1/login', [
                'email' => $email,
                'password' => $password,
            ]);
    }

    protected function withSessionCookie(TestResponse $response): static
    {
        $cookie = $response->getCookie((string) config('session.cookie'));
        $this->unencryptedCookies = [];

        return $this->withCredentials()
            ->withHeaders($this->browserHeaders())
            ->withCookie((string) config('session.cookie'), $cookie->getValue());
    }
}
