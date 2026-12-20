<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Group;
use Tests\PostgresTestCase;

#[Group('tenant')]
class AccountsTest extends PostgresTestCase
{
    public function test_credit_promotions_payments_profit_and_full_return(): void
    {
        $user = $this->seedMember('ledger@example.test','correct-horse',true);
        $db = $this->migrator();
        $role = $db->table('roles')->where('id',$user['role_id']);
        $role->update(['key'=>'manager']);
        $this->withSessionCookie($this->loginRequest('ledger@example.test','correct-horse')->assertOk());
        $branch = $user['branch_id'];
        $url = '/api/v1/register?branch='.$branch;
        $report = '/api/v1/report?branch='.$branch.'&period=day&day='.now('Asia/Bangkok')->toDateString();
        $body = ['branch'=>$branch,'currency'=>'MMK'];
        $path = '/api/v1/accounts';
        $customer = $this->postJson($path,$body+['kind'=>'customer','name'=>'A','phone'=>'123456','active'=>true])->assertOk()->json('id');
        $this->postJson($path,$body+['kind'=>'promotion','code'=>'TEN','percent'=>10])->assertOk();
        $supplier = $this->postJson('/api/v1/suppliers',$body+['name'=>'Vendor','active'=>true])->assertOk()->json('id');
        $this->postJson('/api/v1/products',$body+['name'=>'Tea','barcode'=>'001','category'=>'Drink','stock'=>0,'price'=>100])->assertOk();
        $records = $this->getJson($url)->assertOk();
        $id = $records->json('products.0.id');
        $purchase = $this->postJson('/api/v1/purchases',$body+['supplier_id'=>$supplier,'invoice'=>'1','unpaid'=>100,
            'items'=>[['id'=>$id,'cost'=>50,'qty'=>3]]])->assertOk()->json('id');
        $this->postJson($path,$body+['kind'=>'payment','amount'=>40,'id'=>$purchase,'expected'=>100,'note'=>'Vendor'])->assertOk();
        $this->getJson($url)->assertJsonPath('payment.0.due',60);
        $role->update(['key'=>'cashier']);
        $this->postJson($path,$body)->assertForbidden();
        $this->getJson($report)->assertForbidden();
        $sale = $body+['request_id'=>$this->uuid(),'customer'=>$customer,'promotion'=>$records->json('promotions.0.id'),
            'cash'=>80,'items'=>[['id'=>$id,'qty'=>2,'price'=>100]]];
        $this->postJson('/api/v1/sales',$sale)->assertUnprocessable();
        $sale['credit'] = true;
        $sold = $this->postJson('/api/v1/sales',$sale)->assertOk()->json('id');
        $this->getJson($url)->assertJsonPath('sales.0.total',180)->assertJsonMissingPath('entries');
        $role->update(['key'=>'manager']);
        $this->getJson($url)->assertJsonPath('collection.0.due',100);
        $collect = $body+['kind'=>'collection','id'=>$sold,'amount'=>30,'expected'=>100,'note'=>'Receipt'];
        $this->postJson($path,['amount'=>101]+$collect)->assertConflict();
        $this->postJson($path,$collect)->assertOk();
        $this->postJson($path,$collect)->assertConflict();
        $this->postJson($path,$body+['kind'=>'expense','note'=>'Delivery 1','amount'=>10])->assertOk();
        $this->getJson($report)->assertOk()->assertJsonPath('rows.0.profit',70);
        $refund = $body+['kind'=>'refund','id'=>$sold,'amount'=>110,'note'=>'Return'];
        $this->postJson($path,['amount'=>180]+$refund)->assertConflict();
        $this->postJson($path,$refund)->assertOk();
        $this->postJson($path,$refund)->assertConflict();
        $this->getJson($url)->assertJsonCount(0,'collection')->assertJsonPath('products.0.stock',3)
            ->assertJsonPath('sales.0.refunded',110)->assertJsonPath('today.orders',0);
        $this->getJson($report)->assertJsonPath('rows.0.profit',-10);

        $role->update(['key'=>'cashier']);
        $partialSale = $this->postJson('/api/v1/sales',['request_id'=>$this->uuid()]+$sale)->assertOk()->json('id');
        $role->update(['key'=>'manager']);
        $partial = $body + ['kind'=>'refund','id'=>$partialSale,'amount'=>0,'note'=>'One unit',
            'items'=>[['id'=>$id,'qty'=>1]],'expected_gross'=>0];
        $this->postJson($path,$partial)->assertOk();
        $this->postJson($path,$partial)->assertConflict();
        $this->getJson($url)->assertJsonPath('collection.0.due',10)
            ->assertJsonPath('products.0.stock',2)->assertJsonPath('today.revenue',90);
        $this->getJson($report)->assertJsonPath('rows.0.profit',30);
        $this->postJson($path,['amount'=>80,'expected_gross'=>100]+$partial)->assertOk();
        $this->getJson($url)->assertJsonCount(0,'collection')->assertJsonPath('products.0.stock',3);
        $this->getJson($report)->assertJsonPath('rows.0.profit',-10);
    }
}
