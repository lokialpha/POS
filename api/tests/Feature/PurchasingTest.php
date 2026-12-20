<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Group;
use Tests\PostgresTestCase;

#[Group('tenant')]
class PurchasingTest extends PostgresTestCase
{
    public function test_branch_receiving_is_atomic_and_deduplicated(): void
    {
        $user = $this->seedMember('buyer@example.test','correct-horse',true);
        $other = $this->seedMember('vendor-other@example.test','correct-horse',true);
        $this->migrator()->table('roles')->where('id',$user['role_id'])->update(['key'=>'manager']);
        $this->withSessionCookie($this->loginRequest('buyer@example.test','correct-horse')->assertOk());
        $branch = $user['branch_id'];
        $vendor = ['branch'=>$branch,'name'=>'Supplier A','active'=>true];
        $this->postJson('/api/v1/suppliers',['branch'=>$other['branch_id']]+$vendor)->assertForbidden();
        $supplier = $this->postJson('/api/v1/suppliers',$vendor)->assertOk()->json('id');
        $this->postJson('/api/v1/suppliers',$vendor)->assertUnprocessable();
        $this->postJson('/api/v1/products',['branch'=>$branch,'name'=>'Tea','category'=>'Food','barcode'=>'001','stock'=>3,'price'=>150])->assertOk();
        $url = '/api/v1/register?branch='.$branch;
        $id = $this->getJson($url)->json('products.0.id');
        $line = ['id'=>$id,'qty'=>4,'cost'=>90];
        $order = ['branch'=>$branch,'supplier_id'=>$supplier,'invoice'=>'AB-1','currency'=>'MMK','items'=>[$line]];
        $this->postJson('/api/v1/purchases',['currency'=>'USD']+$order)->assertConflict();
        $this->postJson('/api/v1/purchases',['items'=>[$line,['id'=>$this->uuid()]+$line]]+$order)->assertConflict();
        $this->getJson($url)->assertJsonPath('products.0.stock',3)->assertJsonCount(0,'purchases');
        $this->postJson('/api/v1/purchases',$order)->assertOk()->assertJsonPath('duplicate',false);
        $this->postJson('/api/v1/purchases',['invoice'=>'ab-1']+$order)->assertOk()->assertJsonPath('duplicate',true);
        $this->postJson('/api/v1/purchases',['items'=>[['cost'=>91]+$line]]+$order)->assertConflict();
        $edit = ['active'=>false,'name'=>'New name','id'=>$supplier,'revision'=>1]+$vendor;
        $this->postJson('/api/v1/suppliers',$edit)->assertOk();
        $this->postJson('/api/v1/suppliers',$edit)->assertConflict();
        $this->postJson('/api/v1/purchases',['invoice'=>'AB-2']+$order)->assertConflict();
        $this->getJson($url)->assertJsonPath('products.0.stock',7)->assertJsonPath('products.0.price',150)
            ->assertJsonPath('events.0.reason','Purchase · Supplier A · AB-1')
            ->assertJsonPath('purchases.0.total',360)->assertJsonPath('purchases.0.supplier_name','Supplier A');
    }

    public function test_cashier_cannot_see_or_enter_purchases(): void
    {
        $user = $this->seedMember('no-cost@example.test','correct-horse',true);
        $this->withSessionCookie($this->loginRequest('no-cost@example.test','correct-horse')->assertOk());
        $this->getJson('/api/v1/register?branch='.$user['branch_id'])->assertOk()->assertJsonMissingPath('suppliers')->assertJsonMissingPath('purchases');
        foreach (['suppliers','purchases'] as $path) {
            $this->postJson('/api/v1/'.$path,['branch'=>$user['branch_id']])->assertForbidden();
        }
    }
}
