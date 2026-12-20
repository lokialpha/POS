<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

trait StockOperations
{
    private function lockBranches(string ...$ids): void
    {
        sort($ids, SORT_STRING);
        foreach ($ids as $id) {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?,0))', [$id]);
        }
    }

    private function actor(Request $request, object $branch): array
    {
        return ['tenant_id'=>$branch->tenant_id, 'branch_id'=>$branch->id,
            'actor_id'=>$request->user()->id, 'actor'=>$request->user()->name];
    }

    private function movementValue(string $currency, ?int $amount): void
    {
        DB::select("select set_config('app.movement_currency', ?, true), set_config('app.movement_value', ?, true)",
            [$currency, $amount === null ? 'unknown' : (string) $amount]);
    }

    private function stockRecords(object $branch): array
    {
        if (! in_array($branch->role,['owner','manager'],true)) {
            return [];
        }
        $costs = DB::table('inventory_values')->where('branch_id',$branch->id)->pluck('amount','product_id');
        $returns = DB::table('purchase_returns')->where('branch_id',$branch->id)
            ->whereIn('purchase_id',DB::table('purchases')->where('branch_id',$branch->id)
                ->orderByDesc('id')->limit(100)->select('id'))
            ->orderByDesc('id')->get(['purchase_id','product_id','qty','value','credit','refund','note','actor','created_at']);
        $records = ['values'=>$costs,'supplier_returns'=>$returns];
        if ($branch->role === 'owner') {
            $records['transfers'] = DB::table('stock_transfers')->orderByDesc('id')->limit(100)
                ->get(['id','branch_id','destination','name','barcode','qty','actor','note','created_at']);
        }
        return $records;
    }

    public function openingCost(Request $request): JsonResponse
    {
        $branch = $this->branch($request,'purchasing');
        $data = $request->validate(['product_id'=>'required|uuid','revision'=>'required|integer|min:1',
            'unit_cost'=>'required|integer|between:1,100000000','currency'=>'required|in:MMK,THB,USD']);
        $this->lockBranches($branch->id);
        $product = DB::table('products')->where('branch_id',$branch->id)->where('id',$data['product_id'])
            ->where('revision',$data['revision'])->lockForUpdate()->first();
        abort_unless($product && $product->stock > 0 && ($this->profile($branch)?->currency ?? 'MMK') === $data['currency'],409);
        $scope = ['product_id'=>$product->id,'tenant_id'=>$branch->tenant_id,'branch_id'=>$branch->id,'currency'=>$data['currency']];
        abort_unless(DB::table('inventory_values')->insertOrIgnore($scope+['amount'=>$product->stock*$data['unit_cost']]),409);
        DB::table('opening_costs')->insert($scope+['qty'=>$product->stock,'unit_cost'=>$data['unit_cost'],'actor_id'=>$request->user()->id]);
        return response()->json(['ok'=>true]);
    }

    private function replay(string $table, array $fields): ?JsonResponse
    {
        $prior = DB::table($table)->where('branch_id',$fields['branch_id'])->where('request_id',$fields['request_id'])->first();
        if (! $prior) {
            return null;
        }
        foreach ($fields as $key=>$value) {
            abort_if($key !== 'actor' && (string) $prior->$key !== (string) $value,409);
        }
        return response()->json(['id'=>$prior->id ?? $prior->shift_id,'duplicate'=>true]);
    }

    public function purchaseReturn(Request $request): JsonResponse
    {
        $branch = $this->branch($request,'purchasing');
        $fields = $request->validate([
            'request_id'=>'required|uuid','purchase_id'=>'required|uuid','product_id'=>'required|uuid',
            'currency'=>'required|in:MMK,THB,USD','qty'=>'required|integer|between:1,100000',
            'refund'=>'required|integer|between:0,10000000000000','note'=>'required|string|max:120',
        ]) + $this->actor($request,$branch);
        $request->validate(['returned'=>'required|integer|min:0','due'=>'required|integer|min:0']);
        $this->lockBranches($branch->id);
        if ($duplicate = $this->replay('purchase_returns',$fields)) {
            return $duplicate;
        }
        $purchase = DB::table('purchases')->where('branch_id',$branch->id)->where('id',$fields['purchase_id'])->first();
        abort_unless($purchase && $purchase->currency === $fields['currency']
            && ($this->profile($branch)?->currency ?? 'MMK') === $purchase->currency,409);
        $item = collect(json_decode($purchase->lines,true,512,JSON_THROW_ON_ERROR))->firstWhere('id',$fields['product_id']);
        $prior = (int) DB::table('purchase_returns')->where('purchase_id',$purchase->id)->where('product_id',$fields['product_id'])->sum('qty');
        $due = $this->balances($branch,'payment')->where('d.id',$purchase->id)->first()->due;
        $qty = (int) $fields['qty'];
        abort_unless($item && $prior === $request->integer('returned') && $qty+$prior <= $item['qty']
            && $due === $request->integer('due'),409);
        $value = $qty*$item['cost'];
        $credit = min($value,$due);
        abort_unless($value-$credit === (int) $fields['refund'],409);
        $q = DB::table('products')->where('branch_id',$branch->id)->where('id',$item['id']);
        $product = $q->lockForUpdate()->first();
        abort_unless($product && $product->stock >= $qty,409);

        // Reverse the original invoice value. If stock is depleted or its carrying
        // value is insufficient, record the difference instead of negative stock value.
        $amount = DB::table('inventory_values')->where('product_id',$product->id)->value('amount');
        $released = $amount === null ? null : $value;
        if ($amount !== null && $qty === $product->stock) {
            $released = $amount;
        } elseif ($amount !== null && $value >= $amount) {
            $released = DB::selectOne('select round(?::numeric * ? / ?)::bigint as amount',
                [$amount,$qty,$product->stock])->amount;
        }
        $this->movementValue($purchase->currency,$released === null ? null : -$released);
        DB::select("select set_config('app.stock_note', ?, true)",['Supplier return · '.$purchase->invoice.' · '.$fields['note']]);
        $q->decrement('stock',$qty,['revision'=>DB::raw('revision+1')]);
        $id = DB::table('purchase_returns')->insertGetId($fields+['value'=>$value,'credit'=>$credit,
            'variance'=>$released === null ? null : $value-$released]);
        return response()->json(['id'=>$id]);
    }

    public function transferStock(Request $request): JsonResponse
    {
        $branch = $this->branch($request,'settings');
        $fields = $request->validate([
            'request_id'=>'required|uuid','destination'=>'required|uuid','product_id'=>'required|uuid',
            'barcode'=>'required|alpha_dash:ascii|max:64','currency'=>'required|in:MMK,THB,USD',
            'qty'=>'required|integer|between:1,1000000','note'=>'required|string|max:120',
        ]) + $this->actor($request,$branch);
        $request->validate(['revision'=>'required|integer|min:1']);
        $to = $fields['destination'] = strtolower($fields['destination']);
        abort_if($branch->id === $to,422);
        $this->lockBranches($branch->id,$to);
        if ($duplicate = $this->replay('stock_transfers',$fields)) {
            return $duplicate;
        }
        // Verify tenant-wide ownership before entering a different branch context.
        abort_unless(DB::table('memberships')->where('tenant_id',$branch->tenant_id)
            ->where('user_id',$request->user()->id)->where('status','active')->whereNull('branch_id')->exists(),403);
        $qty = (int) $fields['qty'];
        $source = DB::table('products')->where('branch_id',$branch->id)->where('id',$fields['product_id'])
            ->where('barcode',$fields['barcode'])->where('revision',$request->integer('revision'));
        $item = $source->lockForUpdate()->first();
        abort_unless($item && $item->stock >= $qty && ($this->profile($branch)?->currency ?? 'MMK') === $fields['currency'],409);
        $cost = DB::table('inventory_values')->where('product_id',$item->id)
            ->selectRaw('round(amount::numeric * ? / ?)::bigint as released',[$qty,$item->stock])->first()?->released;
        DB::select("select set_config('app.branch_id', ?, true)",[$to]);
        $destination = DB::table('branches')->where('tenant_id',$branch->tenant_id)
            ->where('id',$to)->where('status','active')->first();
        abort_unless($destination,403);
        $target = DB::table('products')->where('branch_id',$to)->where('barcode',$item->barcode);
        $match = $target->lockForUpdate()->first();
        abort_unless($match && $match->stock+$qty <= 1000000 && ($this->profile($destination)?->currency ?? 'MMK') === $fields['currency'],409);
        $priced = DB::table('inventory_values')->where('product_id',$match->id)->exists();
        abort_if($match->stock > 0 && ($cost !== null) !== $priced,409);
        DB::select("select set_config('app.stock_note', ?, true)",['Transfer in · '.$fields['note']]);
        $this->movementValue($fields['currency'],$cost);
        abort_unless($target->increment('stock',$qty,['revision'=>DB::raw('revision+1')]),409);
        DB::select("select set_config('app.branch_id', ?, true)",[$branch->id]);
        DB::select("select set_config('app.stock_note', ?, true)",['Transfer out · '.$fields['note']]);
        $this->movementValue($fields['currency'],$cost === null ? null : -$cost);
        abort_unless($source->decrement('stock',$qty,['revision'=>DB::raw('revision+1')]),409);
        $id = DB::table('stock_transfers')->insertGetId($fields+['target_id'=>$match->id,'name'=>$item->name]);
        return response()->json(['id'=>$id]);
    }
}
