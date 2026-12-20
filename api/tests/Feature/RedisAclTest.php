<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Redis;
use RedisException;

#[Group('redis')]
class RedisAclTest extends TestCase
{
    public function test_acl_users_are_confined_to_their_key_prefixes(): void
    {
        $tenant = $this->connect('tenant', 'redis_tenant_password');
        $login = $this->connect('login', 'redis_login_password');
        $platform = $this->connect('platform', 'redis_platform_password');

        $this->assertTrue($tenant->set('pos:tenant:session:acl-canary', 'tenant'));
        $this->assertTrue($tenant->set('pos:login:nonce:acl-canary', 'nonce'));
        $this->assertSame('tenant', $tenant->get('pos:tenant:session:acl-canary'));
        $this->assertSame('nonce', $platform->get('pos:login:nonce:acl-canary'));
        $this->assertTrue($platform->set('pos:platform:session:acl-canary', 'platform'));
        $this->assertTrue($login->set('pos:login:rate:acl-canary', 'rate'));
        $this->assertSame('rate', $login->get('pos:login:rate:acl-canary'));

        $this->assertDenied(fn () => $tenant->get('pos:platform:session:acl-canary'));
        $this->assertDenied(fn () => $tenant->set('pos:platform:session:acl-canary', 'no'));
        $this->assertDenied(fn () => $login->get('pos:tenant:session:acl-canary'));
        $this->assertDenied(fn () => $login->get('pos:platform:session:acl-canary'));
        $this->assertDenied(fn () => $platform->get('pos:tenant:session:acl-canary'));
        $this->assertDenied(fn () => $tenant->rawCommand('CONFIG', 'GET', 'dir'));

        $this->assertSame('tenant', $tenant->get('pos:tenant:session:acl-canary'));
        $tenant->del('pos:tenant:session:acl-canary', 'pos:login:nonce:acl-canary');
        $platform->del('pos:platform:session:acl-canary');
        $login->del('pos:login:rate:acl-canary');
    }

    private function connect(string $username, string $secret): Redis
    {
        $password = trim((string) file_get_contents('/run/secrets/'.$secret));
        $redis = new Redis;
        $redis->connect('redis', 6379);
        $redis->auth([$username, $password]);

        return $redis;
    }

    private function assertDenied(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Redis command was allowed');
        } catch (RedisException $exception) {
            $this->assertStringContainsString('NOPERM', $exception->getMessage());
        }
    }
}
