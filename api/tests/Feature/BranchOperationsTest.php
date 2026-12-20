<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Group;
use Tests\PostgresTestCase;

#[Group('tenant')]
class BranchOperationsTest extends PostgresTestCase
{
    private array $member;
    private array $base;
    private string $url;
    private string $supplier;

    private function start(): void
    {
        $email = 'ops-'.$this->uuid().'@example.test';
        $this->member = $this->seedMember($email,'correct-horse');
        $this->role('owner');
        $this->withSessionCookie($this->loginRequest($email,'correct-horse')->assertOk());
        $this->base = ['branch'=>$this->member['branch_id'],'currency'=>'MMK'];
        $this->url = '/api/v1/register?branch='.$this->base['branch'];
        $this->supplier = $this->postJson('/api/v1/suppliers',$this->base+['name'=>'Vendor','active'=>true])->assertOk()->json('id');
    }

    private function role(string $key): void
    {
        $this->migrator()->table('roles')->where('id',$this->member['role_id'])->update(['key'=>$key]);
    }

    private function product(string $code, int $stock = 0, ?string $branch = null): string
    {
        $branch ??= $this->base['branch'];
        $this->postJson('/api/v1/products',['branch'=>$branch,'name'=>'Tea '.$code,'category'=>'Drinks',
            'barcode'=>$code,'price'=>100,'stock'=>$stock])->assertOk();
        return $this->migrator()->table('products')->where('branch_id',$branch)->where('barcode',$code)->value('id');
    }

    private function buy(string $id, int $qty, int $cost, int $unpaid = 0): string
    {
        return $this->postJson('/api/v1/purchases',$this->base+['supplier_id'=>$this->supplier,'invoice'=>$this->uuid(),
            'items'=>[compact('id','qty','cost')],'unpaid'=>$unpaid])->assertOk()->json('id');
    }

    private function sale(array $lines): string
    {
        $items = [];
        foreach ($lines as $id=>$qty) {
            $items[] = compact('id','qty')+['price'=>100];
        }
        $body = $this->base+['request_id'=>$this->uuid(),'cash'=>1000,'items'=>$items];
        $sale = $this->postJson('/api/v1/sales',$body)->assertOk()->json('id');
        $this->postJson('/api/v1/sales',$body)->assertOk()->assertJsonPath('id',$sale);
        return $sale;
    }

    public function test_weighted_cost_and_partial_returns_use_exact_item_costs_and_detailed_report(): void
    {
        $this->start();
        $a = $this->product('A');
        $b = $this->product('B');
        $this->buy($a,3,20);
        $this->buy($a,1,60);
        $this->buy($b,1,85);
        $this->role('cashier');
        $sale = $this->sale([$a=>2,$b=>1]);
        $this->getJson($this->url)->assertOk()->assertJsonMissingPath('values')->assertJsonMissingPath('supplier_returns');
        $snapshot = $this->migrator()->table('sale_costs')->where('sale_id',$sale)->first();
        $this->assertSame(145,$snapshot->cost);
        $this->assertSame(60,json_decode($snapshot->line_costs,true)[$a]);
        $this->role('manager');
        $this->buy($b,1,40);
        $this->postJson('/api/v1/accounts',$this->base+['kind'=>'refund','id'=>$sale,'amount'=>100,
            'note'=>'Return B','expected_gross'=>0,'items'=>[['id'=>$b,'qty'=>1]]])->assertOk();
        $this->getJson($this->url)->assertJsonPath("values.$b",125)->assertJsonPath("values.$a",60);
        $this->getJson('/api/v1/report?details=1&period=month&branch='.$this->base['branch'].'&day='.now('Asia/Bangkok')->toDateString())
            ->assertOk()->assertJsonPath('rows.0.profit',140)->assertJsonPath('items.0.cost',60)->assertJsonPath('items.0.units',2)
            ->assertJsonPath('methods.0.returned',100)->assertJsonPath('methods.0.net',200);
    }

    public function test_customer_return_reverses_checkout_cost_after_the_supplier_return_changes_the_average(): void
    {
        $this->start();
        $this->postJson('/api/v1/products', $this->base + [
            'name' => 'Milk Tea', 'barcode' => 'MT-01', 'category' => 'Drinks', 'price' => 1800, 'stock' => 16,
        ])->assertOk();
        $id = $this->getJson($this->url)->assertOk()->json('products.0.id');
        $this->postJson('/api/v1/opening-costs', $this->base + [
            'product_id' => $id, 'unit_cost' => 750, 'revision' => 1,
        ])->assertOk();

        // 16 at 750 plus 4 at 1,000 gives 20 at 800.
        $invoice = $this->buy($id, 4, 1000, 1500);
        $this->getJson($this->url)->assertOk()->assertJsonPath('products.0.stock', 20)
            ->assertJsonPath("values.$id", 16000)->assertJsonPath('payment.0.due', 1500);
        $this->role('cashier');
        $sale = $this->postJson('/api/v1/sales', $this->base + [
            'request_id' => $this->uuid(), 'cash' => 3600,
            'items' => [['id' => $id, 'qty' => 2, 'price' => 1800]],
        ])->assertOk()->json('id');
        $this->assertSame(1600, $this->migrator()->table('sale_costs')->where('sale_id', $sale)->value('cost'));

        $this->role('owner');
        $supplierReturn = $this->base + [
            'purchase_id' => $invoice, 'product_id' => $id, 'request_id' => $this->uuid(),
            'qty' => 2, 'returned' => 0, 'due' => 1500, 'refund' => 500, 'note' => 'Damaged packaging',
        ];
        $this->postJson('/api/v1/purchase-returns', $supplierReturn)->assertOk();
        $this->getJson($this->url)->assertOk()->assertJsonCount(0, 'payment')
            ->assertJsonPath('supplier_returns.0.credit', 1500)->assertJsonPath('supplier_returns.0.refund', 500)
            ->assertJsonPath('products.0.stock', 16)->assertJsonPath("values.$id", 12400);

        // The remaining stock now averages 775. The customer return must restore 800.
        $customerReturn = $this->base + [
            'kind' => 'refund', 'id' => $sale, 'amount' => 1800, 'expected_gross' => 0,
            'items' => [['id' => $id, 'qty' => 1]], 'note' => 'One item returned',
        ];
        $this->postJson('/api/v1/accounts', $customerReturn)->assertOk();
        $this->postJson('/api/v1/accounts', $customerReturn)->assertConflict();
        $this->getJson($this->url)->assertOk()->assertJsonPath('products.0.stock', 17)
            ->assertJsonPath("values.$id", 13200);
        $this->getJson('/api/v1/report?details=1&period=month&branch='.$this->base['branch'].'&day='.now('Asia/Bangkok')->toDateString())
            ->assertOk()->assertJsonPath('rows.0.net', 1800)->assertJsonPath('rows.0.returned', 1800)
            ->assertJsonPath('rows.0.cost', 800)->assertJsonPath('rows.0.profit', 1000)
            ->assertJsonPath('items.0.units', 1)->assertJsonPath('items.0.cost', 800)
            ->assertJsonPath('methods.0.net', 1800);
    }

    public function test_opening_cost_and_repeated_partial_returns_conserve_the_final_minor_unit(): void
    {
        $this->start();
        $a = $this->product('A',2);
        $cost = $this->base+['product_id'=>$a,'unit_cost'=>10,'revision'=>1];
        $this->postJson('/api/v1/opening-costs',$cost)->assertOk();
        $this->postJson('/api/v1/opening-costs',$cost)->assertConflict();
        $this->buy($a,1,12);
        $this->role('cashier');
        $sold = $this->sale([$a=>3]);
        $this->role('manager');
        foreach ([0,100,200] as $gross) {
            $this->postJson('/api/v1/accounts',$this->base+['kind'=>'refund','id'=>$sold,'amount'=>100,'note'=>'One',
                'expected_gross'=>$gross,'items'=>[['id'=>$a,'qty'=>1]]])->assertOk();
        }
        $this->getJson($this->url)->assertJsonPath("values.$a",32);
        $this->assertEquals(32,$this->migrator()->table('account_entries')->where('sale_id',$sold)->sum('return_cost'));
    }

    public function test_purchase_return_updates_debt_then_refund_once_and_rejects_stale_stock(): void
    {
        $this->start();
        $id = $this->product('X');
        $invoice = $this->buy($id,5,50,130);
        $url = '/api/v1/purchase-returns';
        $body = $this->base+['purchase_id'=>$invoice,'product_id'=>$id,'request_id'=>$this->uuid(),'note'=>'Damaged',
            'qty'=>2,'returned'=>0,'due'=>130,'refund'=>0];
        $this->postJson($url,$body)->assertOk();
        $this->postJson($url,$body)->assertOk()->assertJsonPath('duplicate',true);
        $this->postJson($url,['qty'=>1]+$body)->assertConflict();
        $this->postJson($url,['request_id'=>$this->uuid()]+$body)->assertConflict();
        $this->getJson($this->url)->assertJsonPath('payment.0.due',30)->assertJsonPath("values.$id",150);
        $next = ['request_id'=>$this->uuid(),'returned'=>2,'due'=>30]+$body;
        $this->postJson($url,$next)->assertConflict();
        $this->postJson($url,['refund'=>70]+$next)->assertOk();
        $this->getJson($this->url)->assertJsonCount(0,'payment')->assertJsonPath('products.0.stock',1)
            ->assertJsonPath("values.$id",50)->assertJsonPath('supplier_returns.0.refund',70);
        $this->postJson($url,['request_id'=>$this->uuid(),'returned'=>4,'due'=>0,'refund'=>100]+$body)->assertConflict();
        $this->role('cashier');
        $this->postJson($url,$body)->assertForbidden();
    }

    public function test_only_owner_can_transfer_between_matching_branches_and_preserve_value(): void
    {
        $this->start();
        $to = $this->migrator()->table('branches')->insertGetId(['tenant_id'=>$this->member['tenant_id'],
            'name'=>'East','code'=>'east','status'=>'active']);
        $other = $this->seedMember('other-ops@example.test','correct-horse');
        $a = $this->product('X');
        $this->buy($a,4,25);
        $url = '/api/v1/transfers';
        $body = $this->base+['product_id'=>$a,'barcode'=>'X','revision'=>2,'destination'=>$to,
            'request_id'=>$this->uuid(),'qty'=>2,'note'=>'East order'];
        $this->postJson($url,['destination'=>$other['branch_id']]+$body)->assertForbidden();
        $this->postJson($url,$body)->assertConflict();
        $target = $this->product('X',0,$to);
        $this->postJson($url,$body)->assertOk();
        $this->postJson($url,$body)->assertJsonPath('duplicate',true);
        $this->getJson($this->url)->assertJsonPath('products.0.stock',2)->assertJsonPath("values.$a",50);
        $this->getJson('/api/v1/register?branch='.$to)->assertJsonPath('products.0.stock',2)
            ->assertJsonPath("values.$target",50)->assertJsonCount(1,'transfers');
        $this->role('manager');
        $this->postJson($url,$body)->assertForbidden();
    }

    public function test_supplier_adjustment_keeps_remaining_stock_valued_and_report_reconciles(): void
    {
        $this->start();
        $x = $this->product('X');
        $this->buy($x,3,10);
        $last = $this->buy($x,1,90);
        $this->role('cashier');
        $this->sale([$x=>2]);
        $this->role('manager');
        $this->postJson('/api/v1/purchase-returns',$this->base+['purchase_id'=>$last,'product_id'=>$x,
            'request_id'=>$this->uuid(),'note'=>'Return','qty'=>1,'returned'=>0,'due'=>0,'refund'=>90])->assertOk();
        $this->getJson($this->url)->assertJsonPath("values.$x",30);
        $day = now('Asia/Bangkok')->toDateString();
        $this->getJson('/api/v1/report?period=day&branch='.$this->base['branch'].'&day='.$day)
            ->assertOk()->assertJsonPath('rows.0.cost',60)->assertJsonPath('rows.0.variance',60)
            ->assertJsonPath('rows.0.profit',200);
        $this->getJson('/api/v1/closing?currency=MMK&branch='.$this->base['branch'].'&day='.$day)
            ->assertOk()->assertJsonPath('totals.supplier_refunds',90);
    }

    public function test_unknown_cost_does_not_reprice_old_receipts_or_expose_costs_to_cashiers(): void
    {
        $this->start();
        $x = $this->product('X',3);
        $this->role('cashier');
        $sold = $this->sale([$x=>1]);
        $this->postJson('/api/v1/opening-costs',$this->base)->assertForbidden();
        $this->role('manager');
        $this->postJson('/api/v1/opening-costs',$this->base+['product_id'=>$x,'revision'=>2,'unit_cost'=>70])->assertOk();
        $this->getJson($this->url)->assertJsonPath("values.$x",140);
        $this->getJson('/api/v1/report?details=1&period=day&branch='.$this->base['branch'].'&day='.now('Asia/Bangkok')->toDateString())
            ->assertJsonPath('rows.0.missing',1)->assertJsonPath('rows.0.profit',null)->assertJsonPath('items.0.cost',null);
        $record = $this->migrator()->table('sale_costs')->where('sale_id',$sold)->first();
        $this->assertNull($record->cost);
    }

    public function test_shift_is_optional_and_closes_only_with_current_order_count(): void
    {
        $this->start();
        $a = $this->product('X',5);
        $this->role('cashier');
        $this->sale([$a=>1]);
        $url = '/api/v1/shifts';
        $body = $this->base+['request_id'=>$this->uuid(),'opening'=>200];
        $shift = $this->postJson($url,$body)->assertOk()->json('id');
        $this->postJson($url,$body)->assertJsonPath('duplicate',true);
        $this->postJson($url,['request_id'=>$this->uuid()]+$body)->assertConflict();
        $this->sale([$a=>2]);
        $end = $this->base+['shift_id'=>$shift,'request_id'=>$this->uuid(),'orders'=>1,'counted'=>400,'adjustment'=>0];
        $this->postJson($url,['orders'=>0]+$end)->assertConflict();
        $this->postJson($url,['counted'=>399]+$end)->assertUnprocessable();
        $this->postJson($url,$end)->assertOk();
        $this->postJson($url,$end)->assertJsonPath('duplicate',true);
        $this->sale([$a=>1]);
        $this->role('owner');
        $this->getJson($this->url)->assertJsonPath('shifts.0.orders',1)->assertJsonPath('shifts.0.expected',400);
        $this->postJson($url,$body)->assertForbidden();
    }
}
