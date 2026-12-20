<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Group;
use Tests\PostgresTestCase;

#[Group('tenant')]
class RegisterTest extends PostgresTestCase
{
    public function test_warehouse_can_change_stock_but_not_pricing_or_sales(): void
    {
        $staff = $this->seedMember('warehouse@example.test', 'correct-horse', true);
        $this->migrator()->table('roles')->where('id', $staff['role_id'])->update(['key'=>'warehouse']);
        $item = ['name'=>'Cookie','category'=>'Food','barcode'=>'055','price'=>250,'stock'=>2];
        $id = $this->migrator()->table('products')->insertGetId($item+['tenant_id'=>$staff['tenant_id'],'branch_id'=>$staff['branch_id']]);
        $this->withSessionCookie($this->loginRequest('warehouse@example.test','correct-horse')->assertOk());
        $edit = ['branch'=>$staff['branch_id'],'id'=>$id,'revision'=>1,'stock'=>6]+$item;
        $this->postJson('/api/v1/products', ['price'=>350]+$edit)->assertForbidden();
        $this->postJson('/api/v1/products', $edit)->assertOk();
        $this->postJson('/api/v1/sales', $edit)->assertForbidden();
        $this->getJson('/api/v1/register?branch='.$staff['branch_id'])->assertJsonPath('events.0.remaining',6);
    }

    public function test_owner_inventory_history_and_scope(): void
    {
        $owner = $this->seedMember('owner-store@example.test', 'correct-horse');
        $other = $this->seedMember('elsewhere@example.test', 'correct-horse');
        $this->migrator()->table('roles')->where('id', $owner['role_id'])->update(['key'=>'owner']);
        $this->withSessionCookie($this->loginRequest('owner-store@example.test', 'correct-horse')->assertOk());
        $this->getJson('/api/v1/me')->assertJsonPath('role', 'owner');
        $branch = $owner['branch_id'];
        $item = ['branch'=>$branch,'barcode'=>'011','name'=>'Tea','category'=>'Drinks','price'=>750,'stock'=>4];
        $this->postJson('/api/v1/products', ['branch'=>$other['branch_id']] + $item)->assertForbidden();
        $this->postJson('/api/v1/products', $item)->assertOk();
        $url = '/api/v1/register?branch='.$branch;
        $id = $this->getJson($url)->assertOk()->json('products.0.id');
        $this->postJson('/api/v1/products', ['id'=>$id,'revision'=>1,'note'=>'Restock','stock'=>7]+$item)->assertOk();
        $this->getJson($url)->assertJsonPath('events.0.previous',4)->assertJsonPath('events.0.remaining',7)
            ->assertJsonPath('events.0.reason','Restock');
        $this->postJson('/api/v1/sales', ['branch'=>$branch])->assertForbidden();
        $this->postJson('/api/v1/manage', ['branch'=>$branch,'name'=>'New branch'])->assertOk();
        $this->postJson('/api/v1/manage', ['branch'=>$branch,'name'=>'Branch two','new_code'=>'B2'])->assertOk();
        $this->getJson('/api/v1/branches')->assertJsonCount(2,'branches');
    }

    public function test_receipt_history_pages_are_scoped_searchable_and_use_bangkok_days(): void
    {
        $email = 'history@example.test';
        $password = $this->uuid();
        $staff = $this->seedMember($email, $password, true);
        $other = $this->seedMember('history-other@example.test', $password, true);
        $db = $this->migrator();
        $branch = $staff['branch_id'];
        $scope = ['branch_id'=>$branch, 'tenant_id'=>$staff['tenant_id']];
        $profile = $db->table('receipt_profiles')->insertGetId($scope + [
            'name'=>'Original', 'currency'=>'MMK', 'actor_id'=>$staff['user_id'],
        ]);
        $product = $db->table('products')->insertGetId($scope + [
            'name'=>'Tea', 'barcode'=>'012', 'category'=>'Drinks', 'stock'=>200, 'price'=>500,
        ]);
        $sale = $scope + [
            'cashier_id'=>$staff['user_id'], 'total'=>500, 'cash'=>500, 'fingerprint'=>'history',
            'lines'=>json_encode([['id'=>$product, 'qty'=>1, 'price'=>500, 'name'=>'Tea']], JSON_THROW_ON_ERROR),
            'profile_id'=>$profile, 'created_at'=>'2026-07-02 17:00:00+00',
        ];
        $old = $db->table('sales')->insertGetId([
            'request_id'=>$this->uuid(), 'customer_name'=>'Aye % Win', 'created_at'=>'2026-07-01 17:00:00+00',
            'payment_method'=>'qr', 'payment_ref'=>'Test/OLD_1', 'transferred'=>500, 'cash'=>0,
        ] + $sale);
        $rows = [];
        for ($i = 0; $i < 100; $i++) {
            $rows[] = ['request_id'=>$this->uuid()] + $sale;
        }
        $db->table('sales')->insert($rows);
        $url = '/api/v1/sales?branch='.$branch;
        $this->withSessionCookie($this->loginRequest($email, $password)->assertOk());
        $this->getJson('/api/v1/sales?branch='.$other['branch_id'])->assertForbidden();
        $this->getJson($url.'&from=2026-07-03&to=2026-07-02')->assertUnprocessable();
        $this->getJson($url.'&before='.$this->uuid())->assertUnprocessable();
        foreach (['#'.strtoupper(substr($old, -8)), 'aye %', 'test/old_1'] as $term) {
            $this->getJson($url.'&q='.rawurlencode($term))->assertOk()->assertJsonCount(1, 'sales')
                ->assertJsonPath('sales.0.id', $old)->assertJsonPath('sales.0.profile.name', 'Original');
        }
        $this->getJson($url.'&from=2026-07-02&to=2026-07-02')->assertOk()
            ->assertJsonCount(1, 'sales')->assertJsonPath('sales.0.id', $old);

        $before = '';
        $ids = [];
        for ($i = 0; $i < 5; $i++) {
            $page = $this->getJson($url.$before)->assertOk()->assertJsonCount($i === 4 ? 1 : 25, 'sales');
            $ids = array_merge($ids, array_column($page->json('sales'), 'id'));
            $before = '&before='.$page->json('next');
        }
        $this->assertCount(101, array_unique($ids));
        $page->assertJsonPath('next', null)->assertJsonPath('sales.0.id', $old);
        $db->table('sales')->insert(['request_id'=>$this->uuid(), 'cashier_id'=>$other['user_id'],
            'customer_name'=>'Another cashier'] + $sale);
        $this->getJson($url.'&q=Another')->assertOk()->assertJsonCount(0, 'sales');
        $role = $db->table('roles')->where('id', $staff['role_id']);
        $role->update(['key'=>'manager']);
        $this->getJson($url.'&q=Another')->assertOk()->assertJsonCount(1, 'sales');
        $refund = ['branch'=>$branch, 'id'=>$old, 'kind'=>'refund', 'currency'=>'MMK',
            'note'=>'Old receipt', 'amount'=>500, 'confirmed_refund'=>500,
            'expected_gross'=>0, 'items'=>[['id'=>$product, 'qty'=>1]]];
        $this->postJson('/api/v1/accounts', $refund)->assertOk();
        $this->postJson('/api/v1/accounts', $refund)->assertConflict();
        $this->getJson($url.'&q=test%2Fold_1')->assertJsonPath('sales.0.returned_gross', 500)
            ->assertJsonPath('sales.0.refunded', 500);
        $role->update(['key'=>'warehouse']);
        $this->getJson($url)->assertForbidden();
    }

    public function test_sale_is_atomic_scoped_and_retry_safe(): void
    {
        $member = $this->seedMember('sell@example.test', 'correct-horse', true);
        $other = $this->seedMember('other-shop@example.test', 'correct-horse', true);
        $branch = $member['branch_id'];
        $id = $this->migrator()->table('products')->insertGetId([
            'tenant_id' => $member['tenant_id'], 'branch_id' => $branch,
            'name' => 'Tea', 'barcode' => '001', 'category' => 'Drinks', 'stock' => 4, 'price' => 800,
        ]);
        $this->withSessionCookie($this->loginRequest('sell@example.test', 'correct-horse')->assertOk());
        $this->getJson('/api/v1/register?branch='.$other['branch_id'])->assertForbidden();
        $this->getJson('/api/v1/register?branch='.$branch)->assertOk()->assertJsonCount(1, 'products');
        $payload = ['branch' => $branch, 'cash' => 2000, 'request_id' => $this->uuid(),
            'items' => [['id' => $id, 'qty' => 2, 'price' => 800]]];
        $this->postJson('/api/v1/sales', ['cash' => 5] + $payload)->assertStatus(422);
        $this->assertSame(4, $this->migrator()->table('products')->value('stock'));
        $sale = $this->postJson('/api/v1/sales', $payload)->assertOk();
        $this->postJson('/api/v1/sales', $payload)->assertOk()->assertJsonPath('id', $sale->json('id'));
        $this->getJson('/api/v1/sales/lookup?branch='.$branch.'&request_id='.$payload['request_id'])
            ->assertOk()->assertJsonPath('sale.id', $sale->json('id'));
        $this->postJson('/api/v1/products', ['branch'=>$branch])->assertForbidden();
        $this->postJson('/api/v1/manage', ['branch'=>$branch])->assertForbidden();
        $this->assertSame(1, $this->migrator()->table('stock_events')->where('reason', 'Sale')->count());
        $payload['request_id'] = $this->uuid();
        $payload['items'][0]['qty'] = 3;
        $this->postJson('/api/v1/sales', $payload)->assertConflict();
        $this->assertSame(2, $this->migrator()->table('products')->value('stock'));
        $this->getJson('/api/v1/register?branch='.$branch)->assertJsonPath('today.revenue', 1600);
    }
}
