<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Group;
use Tests\PostgresTestCase;

#[Group('tenant')]
class PaymentsTest extends PostgresTestCase
{
    public function test_only_confirmed_exact_transfers_settle_and_returns_restore_stock(): void
    {
        $user = $this->seedMember('transfer@example.test', 'correct-horse', true);
        $db = $this->migrator();
        $branch = $user['branch_id'];
        $id = $db->table('products')->insertGetId([
            'tenant_id'=>$user['tenant_id'], 'branch_id'=>$branch, 'name'=>'Tea',
            'barcode'=>'0100', 'category'=>'Food', 'stock'=>6, 'price'=>1200,
        ]);
        $this->withSessionCookie($this->loginRequest('transfer@example.test','correct-horse')->assertOk());
        $url = '/api/v1/register?branch='.$branch;
        $sales = '/api/v1/sales';
        $sale = ['branch'=>$branch, 'cash'=>0, 'payment_method'=>'qr', 'payment_ref'=>'QR-01',
            'transferred'=>1200, 'verified'=>true, 'request_id'=>$this->uuid(),
            'items'=>[['id'=>$id, 'price'=>1200, 'qty'=>1]]];
        foreach ([['verified'=>false],['payment_ref'=>''],['transferred'=>1300],['cash'=>100],
            ['credit'=>true],['payment_method'=>'cash'],['payment_method'=>'bank','transferred'=>1000]] as $invalid) {
            $this->postJson($sales,$invalid+$sale)->assertUnprocessable();
        }
        $sold = $this->postJson($sales,$sale)->assertOk()->json('id');
        $this->postJson($sales,$sale)->assertOk()->assertJsonPath('id',$sold);
        $this->getJson($sales.'/lookup?branch='.$branch.'&request_id='.$sale['request_id'])
            ->assertJsonPath('sale.payment_ref','QR-01')->assertJsonPath('sale.cash',0);
        $bank = ['request_id'=>$this->uuid(),'payment_method'=>'bank','payment_ref'=>'qr-01']+$sale;
        $this->postJson($sales,$bank)->assertConflict();
        $bankId = $this->postJson($sales,['payment_ref'=>'BANK/02']+$bank)->assertOk()->json('id');
        $this->getJson($url)->assertJsonPath('today.totals.0.cash',0)->assertJsonPath('today.totals.0.qr',1200)
            ->assertJsonPath('today.totals.0.bank',1200)->assertJsonPath('today.totals.0.credit',0)
            ->assertJsonPath('products.0.stock',4);
        $db->table('roles')->where('id',$user['role_id'])->update(['key'=>'manager']);
        $this->getJson($url)->assertJsonCount(0,'collection');
        $closing = '/api/v1/closing';
        $day = now('Asia/Bangkok')->toDateString();
        $filters = ['branch'=>$branch,'day'=>$day,'currency'=>'MMK'];
        $closingUrl = $closing.'?'.http_build_query($filters);
        $token = $this->getJson($closingUrl)->assertOk()->assertJsonPath('totals.qr',1200)
            ->assertJsonPath('totals.bank',1200)->assertJsonPath('totals.cash',0)->json('token');
        $return = ['branch'=>$branch,'kind'=>'refund','id'=>$sold,'currency'=>'MMK',
            'note'=>'QR reversal','amount'=>1200];
        $this->postJson('/api/v1/accounts', ['id'=>$bankId] + $return)->assertUnprocessable();
        $this->postJson('/api/v1/accounts', $return)->assertUnprocessable();
        $this->postJson('/api/v1/accounts', $return + ['confirmed_refund'=>600])->assertConflict();
        $this->getJson($url)->assertJsonPath('today.totals.0.qr',1200)->assertJsonPath('products.0.stock',4);
        $this->postJson('/api/v1/accounts', $return + ['confirmed_refund'=>1200])->assertOk();
        $this->getJson($url)->assertJsonPath('today.totals.0.qr',0)->assertJsonPath('products.0.stock',5);
        $post = $filters + ['request_id'=>$this->uuid(),'token'=>$token,'opening'=>2000,'counted'=>2400,
            'adjustment'=>500,'note'=>'Test cash adjustment'];
        $this->postJson($closing,$post)->assertConflict();
        $fresh = $this->getJson($closingUrl)->assertJsonPath('totals.refund_qr',1200)->json('token');
        $post['token'] = $fresh;
        $saved = $this->postJson($closing,$post)->assertOk()->json('id');
        $this->postJson($closing,$post)->assertOk()->assertJsonPath('id',$saved);
        $this->getJson($closingUrl)->assertJsonCount(1,'history')->assertJsonPath('history.0.expected',2500)
            ->assertJsonPath('history.0.counted',2400)->assertJsonPath('history.0.changed',false);
        $role = $db->table('roles')->where('id',$user['role_id']);
        $role->update(['key'=>'cashier']);
        $this->getJson($closingUrl)->assertForbidden();
        $this->postJson($closing,$post)->assertForbidden();
    }
}
