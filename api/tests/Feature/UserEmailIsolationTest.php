<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\PostgresTestCase;

#[Group('tenant')]
class UserEmailIsolationTest extends PostgresTestCase
{
    public function test_email_lookup_is_limited_to_the_asserted_email(): void
    {
        $first = $this->seedMember('first@example.test', 'correct-horse');
        $second = $this->seedMember('second@example.test', 'correct-horse');

        $duplicateUserId = $this->migrator()->selectOne(
            'insert into users (name, status) values (?, ?) returning id',
            ['Duplicate', 'active'],
        )->id;

        try {
            $this->migrator()->insert(
                'insert into user_emails (user_id, email) values (?, ?)',
                [$duplicateUserId, 'FIRST@example.test'],
            );
            $this->fail('duplicate email was accepted');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('user_emails_email_unique', $exception->getMessage());
        }

        $this->assertNotSame($first['user_id'], $second['user_id']);

        DB::beginTransaction();
        $this->assertSame(0, DB::table('user_emails')->count());
        DB::select('select set_config(?, ?, true)', ['app.asserted_email', 'first@example.test']);
        $rows = DB::table('user_emails')->get();
        $this->assertCount(1, $rows);
        $this->assertSame($first['user_id'], $rows[0]->user_id);
        $this->assertSame('first@example.test', $rows[0]->email);
        DB::rollBack();

        try {
            DB::connection('pgsql_login')->select('select user_id from user_emails');
            $this->fail('app_login read user_emails');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('permission denied', $exception->getMessage());
        }
    }
}
