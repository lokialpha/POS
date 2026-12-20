<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class PlatformAdminCommand extends Command
{
    protected $signature = 'platform:admin
        {action : grant, revoke, or show}
        {--user= : Target user UUID}
        {--operator= : Operator name recorded on grant and revoke}';

    protected $description = 'Grant, revoke, or show a platform administrator as the migrator';

    public function handle(): int
    {
        if ((string) config('app.role') !== 'migrate') {
            $this->error('platform:admin requires APP_ROLE=migrate.');

            return self::FAILURE;
        }

        if ((string) config('database.default') !== 'pgsql_migrator') {
            $this->error('platform:admin requires the pgsql_migrator connection.');

            return self::FAILURE;
        }

        $role = DB::selectOne('select current_user as role');
        if (($role->role ?? null) !== 'app_migrator') {
            $this->error('platform:admin requires database role app_migrator.');

            return self::FAILURE;
        }

        $action = (string) $this->argument('action');
        $userId = strtolower(trim((string) $this->option('user')));
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $userId) !== 1) {
            $this->error('A valid user UUID is required.');

            return self::FAILURE;
        }

        $user = DB::selectOne('select id from users where id = ?', [$userId]);
        if ($user === null) {
            $this->error('User does not exist.');

            return self::FAILURE;
        }

        if ($action === 'show') {
            return $this->show($userId);
        }

        $operator = trim((string) $this->option('operator'));
        if ($operator === '' || strlen($operator) > 200) {
            $this->error('An operator name is required.');

            return self::FAILURE;
        }

        try {
            if ($action === 'grant') {
                $this->grant($userId, $operator);
                $this->line('status=active');

                return self::SUCCESS;
            }

            if ($action === 'revoke') {
                $this->revoke($userId, $operator);
                $this->line('status=disabled');

                return self::SUCCESS;
            }
        } catch (Throwable) {
            $this->error('platform admin change rolled back.');

            return self::FAILURE;
        }

        $this->error('Action must be grant, revoke, or show.');

        return self::FAILURE;
    }

    private function show(string $userId): int
    {
        $row = DB::selectOne('select status from platform_admins where user_id = ?', [$userId]);
        $this->line('status='.($row->status ?? 'absent'));

        return self::SUCCESS;
    }

    private function grant(string $userId, string $operator): void
    {
        DB::transaction(function () use ($userId, $operator): void {
            $existing = DB::selectOne('select id from platform_admins where user_id = ?', [$userId]);
            if ($existing === null) {
                DB::insert(
                    'insert into platform_admins (user_id, status, created_at, updated_at) values (?, ?, now(), now())',
                    [$userId, 'active'],
                );
            } else {
                DB::update(
                    'update platform_admins set status = ?, updated_at = now() where user_id = ?',
                    ['active', $userId],
                );
            }

            $this->audit($userId, 'platform_admin.grant', $operator);
        });
    }

    private function revoke(string $userId, string $operator): void
    {
        DB::transaction(function () use ($userId, $operator): void {
            $existing = DB::selectOne('select id from platform_admins where user_id = ?', [$userId]);
            if ($existing === null) {
                throw new \RuntimeException('Platform admin row does not exist.');
            }

            DB::update(
                'update platform_admins set status = ?, updated_at = now() where user_id = ?',
                ['disabled', $userId],
            );
            $this->audit($userId, 'platform_admin.revoke', $operator);
        });
    }

    private function audit(string $userId, string $action, string $operator): void
    {
        DB::insert(
            'insert into platform_audit_events (actor_user_id, action, subject_type, subject_id, operator, occurred_at) values (?, ?, ?, ?, ?, now())',
            [$userId, $action, 'platform_admin', $userId, $operator],
        );
    }
}
