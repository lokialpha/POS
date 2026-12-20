<?php

namespace Tests\Feature;

use App\Support\LoginAssertion;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\PostgresTestCase;

#[Group('platform')]
class PlatformSecurityTest extends PostgresTestCase
{
    public function test_platform_login_issues_only_a_platform_session(): void
    {
        $admin = $this->seedMember('platform-login@example.test', 'correct-horse');
        $member = $this->seedMember('platform-member@example.test', 'correct-horse');
        $this->migrator()->insert(
            'insert into platform_admins (user_id, status) values (?, ?)',
            [$admin['user_id'], 'active'],
        );

        $this->postJson('/api/v1/platform/login', [])
            ->assertUnauthorized()->assertJsonPath('message', 'Browser session required.');
        $this->withCredentials()->withHeaders($this->browserHeaders());
        $denied = $this->postJson('/api/v1/platform/login', [
            'email' => 'platform-member@example.test',
            'password' => 'correct-horse',
        ]);
        $denied->assertStatus(401);
        $denied->assertJsonPath('message', 'Invalid credentials.');

        $this->migrator()->update(
            'update platform_admins set status = ? where user_id = ?',
            ['disabled', $admin['user_id']],
        );
        $revoked = $this->postJson('/api/v1/platform/login', [
            'email' => 'platform-login@example.test',
            'password' => 'correct-horse',
        ]);
        $revoked->assertStatus(401);

        $this->migrator()->update(
            'update platform_admins set status = ? where user_id = ?',
            ['active', $admin['user_id']],
        );
        $login = $this->withCredentials()->withHeaders($this->browserHeaders())->postJson('/api/v1/platform/login', [
            'email' => 'Platform-Login@example.test',
            'password' => 'correct-horse',
        ]);
        $login->assertOk();
        $cookie = $login->getCookie('pos_platform_session', false);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertFalse($cookie->isSecure());
        $this->assertSame('lax', strtolower((string) $cookie->getSameSite()));
        $this->assertNull($login->getCookie('pos_session', false));
        $this->assertSame($admin['user_id'], $login->json('user.id'));
        $this->assertTrue((bool) config('session.encrypt'));
        $this->assertSame('pos_platform_session', config('session.cookie'));

        config(['app.role' => 'platform']);
        $listed = $this->withSessionCookie($login)->getJson('/api/v1/platform/tenants');
        $listed->assertOk();
        $this->unencryptedCookies = [];
        $this->defaultCookies = [];
        app('session')->driver()->flush();
        Auth::forgetGuards();
        $foreign = $this->withCredentials()->withHeaders($this->browserHeaders())
            ->withCookie('pos_session', $cookie->getValue())
            ->getJson('/api/v1/platform/tenants');
        $foreign->assertStatus(401);

        $tenantRedis = new \Redis;
        $tenantRedis->connect('redis', 6379);
        $tenantRedis->auth(['tenant', trim((string) file_get_contents('/run/secrets/redis_tenant_password'))]);
        $tenantRedis->set('pos:tenant:session:isolation-canary', 'tenant-session');
        $logout = $this->withSessionCookie($login)->postJson('/api/v1/platform/logout');
        $logout->assertOk();
        $this->assertSame('tenant-session', $tenantRedis->get('pos:tenant:session:isolation-canary'));
        $tenantRedis->del('pos:tenant:session:isolation-canary');
        $this->withSessionCookie($login)->getJson('/api/v1/platform/tenants')->assertStatus(401);

        $this->assertSame(LoginAssertion::AUDIENCE_PLATFORM, config('login.audience'));
    }

    public function test_platform_operations_require_an_active_admin_and_are_audited(): void
    {
        $admin = $this->seedMember('admin@example.test', 'correct-horse');
        $other = $this->seedMember('person@example.test', 'correct-horse');
        $this->migrator()->insert(
            'insert into platform_admins (user_id, status) values (?, ?)',
            [$admin['user_id'], 'active'],
        );

        config(['app.role' => 'platform']);
        $denied = $this->callAs($other['user_id'])->getJson('/api/v1/platform/tenants');
        $denied->assertStatus(401);
        $denied->assertJsonPath('message', 'Unauthenticated.');
        $this->assertSame(0, $this->migrator()->table('platform_audit_events')->count());

        $allowed = $this->callAs($admin['user_id'])->getJson('/api/v1/platform/tenants');
        $allowed->assertOk();
        $this->assertCount(2, $allowed->json('tenants'));
        $this->assertSame(1, $this->migrator()->table('platform_audit_events')->count());
        $audit = $this->migrator()->table('platform_audit_events')->first();
        $this->assertSame($admin['user_id'], $audit->actor_user_id);
        $this->assertSame('tenants.index', $audit->action);
        $this->assertNull($audit->operator);
        $this->assertNotEmpty($audit->occurred_at);

        try {
            DB::connection('pgsql')->select(
                'select app.platform_admin_active(?::uuid)',
                [$admin['user_id']],
            );
            $this->fail('tenant connection executed platform_admin_active');
        } catch (\Illuminate\Database\QueryException $exception) {
            $this->assertStringContainsString('permission denied', $exception->getMessage());
        }
    }

    public function test_a_revoked_session_cannot_list_tenants(): void
    {
        $member = $this->seedMember('revoked@example.test', 'example-password');
        $this->migrator()->table('platform_admins')->insert(['user_id' => $member['user_id'], 'status' => 'active']);
        config(['app.role' => 'platform']);
        $session = $this->callAs($member['user_id'])->getJson('/api/v1/platform/tenants');
        $session->assertOk();
        $this->migrator()->table('platform_admins')->where('user_id', $member['user_id'])->update(['status' => 'disabled']);
        $this->withSessionCookie($session)->getJson('/api/v1/platform/tenants')->assertUnauthorized();
        $this->assertSame(1, $this->migrator()->table('platform_audit_events')->count());
    }

    public function test_admin_catalog_and_staff(): void
    {
        $m = $this->seedMember('admin-store@example.test', 'correct-horse', true);
        $this->migrator()->table('platform_admins')->insert(['user_id' => $m['user_id'], 'status' => 'active']);
        config(['app.role' => 'platform']);
        $this->callAs($m['user_id']);
        $data = ['branch' => $m['branch_id'], 'barcode' => '01', 'price' => 1200, 'name' => 'Tea', 'stock' => 4, 'category' => 'Tea'];
        $this->postJson('/api/v1/platform/products', $data)->assertOk();
        $row = $this->getJson('/api/v1/platform/register?branch='.$m['branch_id'])->assertOk()->json('products.0');
        $this->getJson('/api/v1/platform/sales?branch='.$m['branch_id'])->assertOk()
            ->assertJsonCount(0, 'sales')->assertJsonPath('next', null);
        $edit = ['id' => $row['id'], 'revision' => 1, 'stock' => 6] + $data;
        $this->postJson('/api/v1/platform/products', $edit)->assertOk();
        $this->postJson('/api/v1/platform/products', $edit)->assertConflict();
        $this->postJson('/api/v1/platform/manage', ['branch' => $m['branch_id'], 'membership' => $m['membership_id'], 'status' => 'disabled'])->assertOk();
    }

    private function callAs(string $userId): static
    {
        $session = app('session')->driver();
        $session->start();
        $session->put(Auth::guard('web')->getName(), $userId);
        $session->save();

        return $this->withCredentials()
            ->withHeaders($this->browserHeaders())
            ->withCookie(config('session.cookie'), $session->getId());
    }
}
