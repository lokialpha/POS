<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Group;
use Tests\PostgresTestCase;

#[Group('tenant')]
class BusinessTest extends PostgresTestCase
{
    private function owner(string $email): string
    {
        $owner = $this->seedMember($email, 'correct-horse');
        $this->migrator()->table('roles')->where('id', $owner['role_id'])->update(['key' => 'owner']);
        $this->withSessionCookie($this->loginRequest($email, 'correct-horse')->assertOk());

        return $owner['branch_id'];
    }

    public function test_employee_creation_and_reset_are_scoped(): void
    {
        $other = $this->seedMember('outside@example.test', 'correct-horse', true);
        $branch = $this->owner('employer@example.test');
        $staff = ['branch' => $branch, 'name' => 'Employee', 'email' => 'employee@example.test',
            'role' => 'manager', 'password' => 'temporary-key', 'password_confirmation' => 'temporary-key'];
        $this->postJson('/api/v1/staff', ['branch' => $other['branch_id']] + $staff)->assertConflict();
        $this->postJson('/api/v1/staff', ['role' => 'owner'] + $staff)->assertUnprocessable();
        $this->postJson('/api/v1/staff', $staff)->assertOk();
        $this->postJson('/api/v1/staff', $staff)->assertConflict();
        $url = '/api/v1/register?branch='.$branch;
        $id = $this->getJson($url)->assertJsonPath('staff.0.name', 'Employee')->json('staff.0.id');
        $reset = ['email' => 'employer@example.test', 'current_password' => 'correct-horse',
            'password' => 'replacement-key', 'password_confirmation' => 'replacement-key'];
        $this->postJson('/api/v1/password', ['membership' => $other['membership_id']] + $reset)->assertForbidden();
        $this->postJson('/api/v1/password', ['membership' => $id] + $reset)->assertOk();
        $this->postJson('/api/v1/manage', ['branch' => $branch, 'membership' => $id, 'status' => 'disabled'])->assertOk();
        $this->getJson($url)->assertJsonPath('staff.0.status', 'disabled');
        $this->postJson('/api/v1/manage', ['branch' => $branch, 'membership' => $id, 'status' => 'active'])->assertOk();
        $this->loginRequest($staff['email'], 'temporary-key')->assertUnauthorized();
        $this->loginRequest($staff['email'], 'replacement-key')->assertOk();
    }

    public function test_temporary_access_requires_change(): void
    {
        $email = 'rotate@example.test';
        $user = $this->seedMember($email, 'correct-horse', true);
        $this->migrator()->table('users')->where('id', $user['user_id'])->update(['change_required' => true]);
        $this->withSessionCookie($this->loginRequest($email, 'correct-horse')->assertOk());
        $this->getJson('/api/v1/me')->assertJsonPath('change_required', true);
        $this->getJson('/api/v1/branches')->assertForbidden();
        $change = ['email' => $email, 'current_password' => 'correct-horse',
            'password' => 'replacement-key', 'password_confirmation' => 'replacement-key'];
        $this->postJson('/api/v1/password', ['current_password' => 'wrong'] + $change)->assertUnprocessable();
        $this->postJson('/api/v1/password', $change)->assertOk();
        $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->loginRequest($email, 'replacement-key')->assertOk();
    }

    public function test_receipt_and_retry_keep_original_profile_and_currency(): void
    {
        $user = $this->seedMember('currency@example.test', 'correct-horse', true);
        $branch = $user['branch_id'];
        $scope = ['tenant_id' => $user['tenant_id'], 'branch_id' => $branch];
        $profiles = $this->migrator()->table('receipt_profiles');
        $first = $profiles->insertGetId($scope + [
            'name' => 'Original', 'currency' => 'THB', 'actor_id' => $user['user_id'],
        ]);
        $id = $this->migrator()->table('products')->insertGetId($scope + [
            'barcode'=>'011', 'name'=>'Tea', 'category'=>'Drinks', 'price'=>2550, 'stock'=>4,
        ]);
        $this->withSessionCookie($this->loginRequest('currency@example.test', 'correct-horse')->assertOk());
        $this->postJson('/api/v1/settings', ['branch' => $branch])->assertForbidden();
        $this->postJson('/api/v1/staff', ['branch' => $branch])->assertForbidden();
        $sale = ['branch'=>$branch, 'request_id'=>$this->uuid(), 'currency'=>'THB', 'cash'=>3000,
            'items'=>[['id'=>$id, 'qty'=>1, 'price'=>2550]]];
        $key = $this->postJson('/api/v1/sales', $sale)->assertOk()->json('id');
        $profiles->insert($scope + [
            'name'=>'Changed', 'currency'=>'USD', 'actor_id'=>$user['user_id'],
        ]);
        $this->postJson('/api/v1/sales', $sale)->assertOk()->assertJsonPath('id', $key);
        $sale['request_id'] = $this->uuid();
        $this->postJson('/api/v1/sales', $sale)->assertConflict();
        $sale['currency'] = 'USD';
        $this->postJson('/api/v1/sales', $sale)->assertOk();
        $this->getJson('/api/v1/register?branch='.$branch)->assertJsonCount(2, 'today.totals')
            ->assertJsonPath('today.orders', 2)->assertJsonPath('today.revenue', null)
            ->assertJsonPath('profiles.'.$first.'.name', 'Original')->assertJsonPath('profile.name', 'Changed');
    }

    public function test_currency_change_requires_complete_repricing(): void
    {
        $branch = $this->owner('receipt@example.test');
        $url = '/api/v1/register?branch='.$branch;
        $item = ['branch'=>$branch,'barcode'=>'011','name'=>'Tea','category'=>'Drinks','price'=>750,'stock'=>4];
        $this->postJson('/api/v1/products', $item)->assertOk();
        $id = $this->getJson($url)->json('products.0.id');
        $profile = ['branch'=>$branch, 'name'=>'Market', 'currency'=>'THB', 'prices'=>[]];
        $this->postJson('/api/v1/settings', $profile)->assertConflict();
        $profile['prices'][] = ['id'=>$id, 'revision'=>1, 'price'=>2550];
        $this->postJson('/api/v1/settings', $profile)->assertOk();
        $this->postJson('/api/v1/settings', $profile)->assertConflict();
        $this->postJson('/api/v1/products', $item)->assertConflict();
        $this->getJson($url)->assertJsonPath('profile.currency','THB')
            ->assertJsonPath('products.0.price',2550)->assertJsonPath('products.0.stock',4);
    }
}
