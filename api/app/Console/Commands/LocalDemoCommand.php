<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class LocalDemoCommand extends Command
{
    protected $signature = 'pos:demo';

    protected $description = 'Initialize an empty local POS with a cashier and a separate console administrator';

    public function handle(): int
    {
        if (! app()->environment('local') || config('app.role') !== 'migrate'
            || config('database.default') !== 'pgsql_migrator'
            || config('database.connections.pgsql_migrator.host') !== 'postgres'
            || DB::selectOne("select current_database() = 'pos' and current_user = 'app_migrator' as ok")->ok !== true) {
            $this->error('Only available through the local POS migrator.');

            return self::FAILURE;
        }

        // Accept two independent passwords through a private stdin pipe, never CLI arguments.
        $cashier = trim((string) fgets(STDIN));
        $admin = trim((string) fgets(STDIN));
        if ($cashier === $admin || min(strlen($cashier), strlen($admin)) < 16
            || max(strlen($cashier), strlen($admin)) > 64) {
            $this->error('Supply two different 16–64 byte passwords on stdin.');

            return self::FAILURE;
        }

        return DB::transaction(function () use ($cashier, $admin): int {
            DB::statement('LOCK TABLE users, tenants IN SHARE ROW EXCLUSIVE MODE');
            if (DB::table('users')->exists() || DB::table('tenants')->exists()) {
                $this->error('Refusing to modify a populated database.');

                return self::FAILURE;
            }

            $tenant = DB::table('tenants')->insertGetId([
                'name' => 'Ace Market', 'slug' => 'ace-market', 'status' => 'active',
            ]);
            $branch = DB::table('branches')->insertGetId([
                'tenant_id' => $tenant, 'name' => 'Main store', 'code' => 'MAIN', 'status' => 'active',
            ]);
            $role = DB::table('roles')->insertGetId([
                'tenant_id' => $tenant, 'name' => 'Cashier', 'key' => 'cashier',
            ]);
            $user = $this->createUser('Demo Cashier', 'cashier@ace.test', $cashier);
            DB::table('memberships')->insert([
                'tenant_id' => $tenant, 'branch_id' => $branch, 'user_id' => $user,
                'role_id' => $role, 'status' => 'active',
            ]);
            $operator = $this->createUser('Demo Admin', 'admin@ace.test', $admin);
            if ($this->callSilent('platform:admin', [
                'action' => 'grant', '--user' => $operator, '--operator' => 'local-demo',
            ]) !== self::SUCCESS) {
                throw new RuntimeException('Could not provision the local console.');
            }

            $this->info('Created Ace Market with separate cashier and console accounts.');

            return self::SUCCESS;
        });
    }

    private function createUser(string $name, string $email, string $password): string
    {
        $id = DB::table('users')->insertGetId(['name' => $name, 'status' => 'active']);
        $identity = ['user_id' => $id, 'email' => $email];
        DB::table('user_emails')->insert($identity);
        DB::table('user_credentials')->insert($identity + ['password' => Hash::make($password)]);

        return $id;
    }
}
