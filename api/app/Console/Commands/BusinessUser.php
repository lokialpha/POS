<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class BusinessUser extends Command
{
    protected $signature = 'pos:provision {shop} {role} {email} {name} {--branch=} {--new-shop=}';
    protected $description = 'Provision a new local store owner or branch employee using the migrator';

    public function handle(): int
    {
        if (! app()->environment('local') || config('app.role') !== 'migrate'
            || config('database.default') !== 'pgsql_migrator'
            || config('database.connections.pgsql_migrator.host') !== 'postgres'
            || ! DB::selectOne("select current_database()='pos' and current_user='app_migrator' as ok")->ok) {
            return self::FAILURE;
        }
        $role = $this->argument('role');
        $shop = $this->argument('shop');
        $email = strtolower(trim($this->argument('email')));
        $name = trim($this->argument('name'));
        if (Validator::make(compact('role', 'shop', 'email', 'name'), [
            'role' => 'required|in:owner,manager,cashier,warehouse', 'email' => 'required|email|max:254',
            'name' => 'required|max:100', 'shop' => 'required|alpha_dash:ascii|max:60',
        ])->fails() || ($this->option('new-shop') && $role !== 'owner')) {
            $this->error('Check the shop slug, role, email and name.');
            return self::FAILURE;
        }
        $password = stream_isatty(STDIN) ? $this->secret('New password') : trim((string) fgets(STDIN));
        if (strlen((string) $password) < 16 || strlen($password) > 64) {
            $this->error('Use a password of 16–64 bytes.');
            return self::FAILURE;
        }
        return DB::transaction(function () use ($role, $shop, $email, $name, $password) {
            $tenant = DB::table('tenants')->where('slug', $shop)->first();
            if (DB::table('user_emails')->whereRaw('lower(email)=?', [$email])->exists()
                || DB::table('user_credentials')->whereRaw('lower(email)=?', [$email])->exists()
                || ($tenant && ($tenant->status !== 'active' || $this->option('new-shop')))
                || (! $tenant && ! $this->option('new-shop'))) {
                $this->error('Invalid store or email already in use. No changes.');
                return self::FAILURE;
            }
            if (! $tenant) {
                $tenantId = DB::table('tenants')->insertGetId(['slug'=>$shop,'name'=>$this->option('new-shop'),'status'=>'active']);
                DB::table('branches')->insert(['tenant_id'=>$tenantId,'name'=>'Main store','code'=>'MAIN','status'=>'active']);
            } else {
                $tenantId = $tenant->id;
            }
            $branchId = null;
            if ($role !== 'owner') {
                $branchId = DB::table('branches')->where('tenant_id', $tenantId)->where('code', $this->option('branch'))
                    ->where('status','active')->value('id');
                if (! $branchId) {
                    $this->error('Specify an active branch code.');
                    return self::FAILURE;
                }
            }
            $roleData = ['tenant_id'=>$tenantId, 'key'=>$role];
            $roleId = DB::table('roles')->where($roleData)->value('id')
                ?? DB::table('roles')->insertGetId($roleData + ['name'=>ucfirst($role)]);
            $user = DB::table('users')->insertGetId(['name'=>$name,'status'=>'active']);
            $identity = ['user_id'=>$user,'email'=>$email];
            DB::table('user_emails')->insert($identity);
            DB::table('user_credentials')->insert($identity + ['password'=>Hash::make($password)]);
            DB::table('memberships')->insert(['tenant_id'=>$tenantId,'user_id'=>$user,'role_id'=>$roleId,
                'branch_id'=>$branchId,'status'=>'active']);
            $this->info('New business account provisioned.');
            return self::SUCCESS;
        });
    }
}
