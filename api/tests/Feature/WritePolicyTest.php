<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\PostgresTestCase;

#[Group('tenant')]
class WritePolicyTest extends PostgresTestCase
{
    public function test_write_policies_are_scoped_and_preserve_tenant_access(): void
    {
        $member = $this->seedMember('policy@example.test', 'example-password');
        $db = $this->migrator();
        $this->assertSame(6, $db->selectOne(<<<'SQL'
            select count(*) as n from pg_policies where schemaname = 'public'
            and roles = '{app_tenant}'::name[]
            and policyname in ('tenants_update','branches_tenant_write','users_update_self',
                'memberships_tenant_write','roles_tenant_write','role_permissions_tenant_write')
        SQL)->n);
        $this->assertSame(0, $db->selectOne(<<<'SQL'
            select count(*) as n from pg_policies where schemaname = 'public'
            and cmd <> 'SELECT' and 'public' = any(roles)
        SQL)->n);

        foreach (['pgsql_platform' => 0, 'pgsql' => 1] as $name => $expected) {
            $connection = DB::connection($name);
            $connection->transaction(function () use ($connection, $member, $expected) {
                $connection->select('select set_config(?, ?, true)', ['app.user_id', $member['user_id']]);
                $connection->select('select set_config(?, ?, true)', ['app.tenant_id', $member['tenant_id']]);
                $this->assertSame($expected, $connection->table('branches')
                    ->where('id', $member['branch_id'])->update(['name' => 'Main shop']));
            });
        }
    }

    public function test_audit_events_are_append_only_for_platform(): void
    {
        $rights = $this->migrator()->selectOne(<<<'SQL'
            select has_table_privilege('app_superadmin','platform_audit_events','INSERT') as append_ok,
                has_table_privilege('app_superadmin','platform_audit_events','UPDATE,DELETE,TRUNCATE') as mutable,
                has_table_privilege('app_superadmin','permissions','INSERT,UPDATE,DELETE') as global_writes
        SQL);
        $this->assertTrue($rights->append_ok);
        $this->assertFalse($rights->mutable);
        $this->assertFalse($rights->global_writes);
        $this->assertSame(['INSERT', 'SELECT'], $this->migrator()->table('pg_policies')
            ->where('tablename', 'platform_audit_events')->orderBy('cmd')->pluck('cmd')->all());
    }
}
