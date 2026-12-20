<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\PostgresTestCase;

#[Group('platform')]
class PlatformAdminCommandTest extends PostgresTestCase
{
    public function test_grant_requires_the_migrate_role_and_connection(): void
    {
        $member = $this->seedMember('grant-role@example.test', 'correct-horse');

        config(['app.role' => 'tenant', 'database.default' => 'pgsql_migrator']);
        $this->artisan('platform:admin', $this->grantArgs($member['user_id']))->assertExitCode(1);
        $this->assertSame(0, $this->migrator()->table('platform_admins')->count());

        config(['app.role' => 'platform', 'database.default' => 'pgsql_migrator']);
        $this->artisan('platform:admin', $this->grantArgs($member['user_id']))->assertExitCode(1);

        config(['app.role' => 'migrate', 'database.default' => 'pgsql']);
        $this->artisan('platform:admin', $this->grantArgs($member['user_id']))->assertExitCode(1);
        $this->assertSame(0, $this->migrator()->table('platform_admins')->count());
    }

    public function test_grant_validates_operator_uuid_and_user(): void
    {
        $member = $this->seedMember('grant-validate@example.test', 'correct-horse');
        $this->asMigrator();

        $this->artisan('platform:admin', [
            'action' => 'grant',
            '--user' => $member['user_id'],
        ])->assertExitCode(1);

        $this->artisan('platform:admin', [
            'action' => 'grant',
            '--user' => 'not-a-uuid',
            '--operator' => 'auditor',
        ])->assertExitCode(1);

        $this->artisan('platform:admin', [
            'action' => 'grant',
            '--user' => '11111111-1111-7111-8111-111111111111',
            '--operator' => 'auditor',
        ])->assertExitCode(1);

        $this->assertSame(0, $this->migrator()->table('platform_admins')->count());
    }

    public function test_grant_revoke_and_regrant_are_audited(): void
    {
        $member = $this->seedMember('grant-life@example.test', 'correct-horse');
        $this->asMigrator();

        $this->artisan('platform:admin', $this->grantArgs($member['user_id']))
            ->expectsOutputToContain('status=active')
            ->assertExitCode(0);

        $this->assertSame('active', $this->migrator()->table('platform_admins')->where('user_id', $member['user_id'])->value('status'));
        $grant = $this->migrator()->table('platform_audit_events')->where('action', 'platform_admin.grant')->first();
        $this->assertSame($member['user_id'], $grant->actor_user_id);
        $this->assertSame($member['user_id'], $grant->subject_id);
        $this->assertSame('platform_admin', $grant->subject_type);
        $this->assertSame('auditor', $grant->operator);

        $this->artisan('platform:admin', [
            'action' => 'revoke',
            '--user' => $member['user_id'],
            '--operator' => 'auditor',
        ])->expectsOutputToContain('status=disabled')->assertExitCode(0);

        $this->assertSame('disabled', $this->migrator()->table('platform_admins')->where('user_id', $member['user_id'])->value('status'));
        $revoke = $this->migrator()->table('platform_audit_events')->where('action', 'platform_admin.revoke')->first();
        $this->assertSame('auditor', $revoke->operator);

        $this->artisan('platform:admin', $this->grantArgs($member['user_id']))->assertExitCode(0);
        $this->assertSame('active', $this->migrator()->table('platform_admins')->where('user_id', $member['user_id'])->value('status'));
        $this->assertSame(2, $this->migrator()->table('platform_audit_events')->where('action', 'platform_admin.grant')->count());
    }

    public function test_show_does_not_write(): void
    {
        $member = $this->seedMember('grant-show@example.test', 'correct-horse');
        $this->asMigrator();

        $this->artisan('platform:admin', [
            'action' => 'show',
            '--user' => $member['user_id'],
        ])->expectsOutputToContain('status=absent')->assertExitCode(0);

        $this->assertSame(0, $this->migrator()->table('platform_admins')->count());
        $this->assertSame(0, $this->migrator()->table('platform_audit_events')->count());
    }

    public function test_audit_failure_rolls_back_the_admin_change(): void
    {
        $member = $this->seedMember('grant-rollback@example.test', 'correct-horse');
        $this->asMigrator();

        DB::listen(function ($query): void {
            if (str_contains($query->sql, 'platform_audit_events')) {
                throw new RuntimeException('audit failed');
            }
        });

        $this->artisan('platform:admin', $this->grantArgs($member['user_id']))->assertExitCode(1);
        $this->assertSame(0, $this->migrator()->table('platform_admins')->count());
    }

    public function test_superadmin_cannot_write_platform_admins_and_http_cannot_appoint(): void
    {
        $member = $this->seedMember('grant-http@example.test', 'correct-horse');
        $platform = DB::connection('pgsql_platform');

        $row = $platform->selectOne('select count(*) as total from platform_admins');
        $this->assertSame(0, (int) $row->total);

        try {
            $platform->insert(
                'insert into platform_admins (user_id, status) values (?, ?)',
                [$member['user_id'], 'active'],
            );
            $this->fail('app_superadmin inserted a platform admin');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('permission denied', $exception->getMessage());
        }

        $this->asMigrator();
        $this->artisan('platform:admin', $this->grantArgs($member['user_id']))->assertExitCode(0);
        $this->artisan('platform:admin', [
            'action' => 'revoke',
            '--user' => $member['user_id'],
            '--operator' => 'auditor',
        ])->assertExitCode(0);

        try {
            $platform->update(
                'update platform_admins set status = ? where user_id = ?',
                ['active', $member['user_id']],
            );
            $this->fail('app_superadmin updated a platform admin');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('permission denied', $exception->getMessage());
        }

        try {
            $platform->delete('delete from platform_admins where user_id = ?', [$member['user_id']]);
            $this->fail('app_superadmin deleted a platform admin');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('permission denied', $exception->getMessage());
        }

        foreach (['pgsql', 'pgsql_login'] as $name) {
            try {
                DB::connection($name)->select('select id from platform_admins');
                $this->fail($name.' read platform_admins');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('permission denied', $exception->getMessage());
            }
        }

        $this->postJson('/api/v1/platform/admins')->assertNotFound();
        $this->assertSame('disabled', $this->migrator()->table('platform_admins')->where('user_id', $member['user_id'])->value('status'));
    }

    /**
     * @return array<string, string>
     */
    private function grantArgs(string $userId): array
    {
        return [
            'action' => 'grant',
            '--user' => $userId,
            '--operator' => 'auditor',
        ];
    }

    private function asMigrator(): void
    {
        config([
            'app.role' => 'migrate',
            'database.default' => 'pgsql_migrator',
        ]);
    }
}
