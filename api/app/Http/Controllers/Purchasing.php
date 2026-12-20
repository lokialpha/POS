<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

trait Purchasing
{
    private function purchasing(object $branch): array
    {
        if (! in_array($branch->role, ['owner', 'manager'], true)) {
            return [];
        }

        return [
            'suppliers' => DB::table('suppliers')->where('branch_id', $branch->id)->orderBy('name')
                ->get(['id','name','phone','address','active','revision']),
            'purchases' => DB::table('purchases')->where('branch_id', $branch->id)->orderByDesc('id')
                ->limit(100)->get(['id','invoice','supplier_name','actor','total','unpaid','lines','currency','created_at']),
        ];
    }

    public function supplier(Request $request): JsonResponse
    {
        $branch = $this->branch($request, 'purchasing');
        $data = $request->validate([
            'name' => 'required|string|max:100', 'phone' => 'nullable|string|max:40',
            'address' => 'nullable|string|max:200', 'active' => 'required|boolean',
        ]);
        $request->validate(['id' => 'sometimes|required|uuid','revision' => 'required_with:id|integer|min:1']);
        DB::select('select pg_advisory_xact_lock(hashtextextended(?,0))', [$branch->id]);
        $query = DB::table('suppliers')->where('branch_id', $branch->id);
        $id = $request->input('id');
        abort_if((clone $query)->whereRaw('lower(name)=lower(?)', [$data['name']])
            ->when($id, fn ($q) => $q->where('id','<>',$id))->exists(), 422);
        if ($id) {
            abort_unless($query->where('id',$id)->where('revision',$request->integer('revision'))
                ->update($data + ['revision'=>DB::raw('revision + 1')]), 409);
        } else {
            $id = DB::table('suppliers')->insertGetId($data + ['tenant_id'=>$branch->tenant_id,'branch_id'=>$branch->id]);
        }

        return response()->json(['id'=>$id]);
    }

    public function receive(Request $request): JsonResponse
    {
        $branch = $this->branch($request, 'purchasing');
        $data = $request->validate([
            'supplier_id'=>'required|uuid', 'invoice'=>'required|string|max:64|regex:/^[\pL\pN._\/-]+$/u',
            'unpaid'=>'sometimes|integer|min:0|max:1000000000000000','currency'=>'required|in:MMK,THB,USD', 'items'=>'required|array|list|min:1|max:100',
            'items.*'=>'array:id,qty,cost', 'items.*.id'=>'required|uuid|distinct:ignore_case',
            'items.*.qty'=>'required|integer|min:1|max:100000', 'items.*.cost'=>'required|integer|min:1|max:100000000',
        ]);
        // EstablishIdentityContext commits the receipt and every stock movement together.
        DB::select('select pg_advisory_xact_lock(hashtextextended(?,0))', [$branch->id]);
        $supplier = DB::table('suppliers')->where('branch_id',$branch->id)->where('id',$data['supplier_id'])->first();
        abort_unless($supplier, 403);
        $items = array_map(fn ($item) => [
            'id'=>strtolower($item['id']), 'qty'=>(int) $item['qty'], 'cost'=>(int) $item['cost'],
        ], $data['items']);
        $prior = DB::table('purchases')->where('supplier_id',$supplier->id)
            ->whereRaw('lower(invoice)=lower(?)', [$data['invoice']])->first();
        if ($prior) {
            $previous = json_decode($prior->lines,true,512,JSON_THROW_ON_ERROR);
            abort_unless($prior->unpaid === $request->integer('unpaid') && $prior->currency === $data['currency'] && count($previous) === count($items), 409);
            foreach ($items as $i => $item) {
                abort_unless(array_intersect_key($previous[$i], $item) == $item, 409);
            }

            return response()->json(['id'=>$prior->id,'duplicate'=>true]);
        }
        abort_unless($supplier->active && ($this->profile($branch)?->currency ?? 'MMK') === $data['currency'], 409);
        DB::select('select set_config(?, ?, true)', ['app.stock_note','Purchase · '.$supplier->name.' · '.$data['invoice']]);
        $total = 0;
        $lines = [];
        foreach ($items as $item) {
            $query = DB::table('products')->where('branch_id',$branch->id)->where('id',$item['id']);
            $product = $query->lockForUpdate()->first();
            abort_unless($product && $product->stock + $item['qty'] <= 1000000, 409);
            $total += $item['qty'] * $item['cost'];
            $lines[] = $item + ['name'=>$product->name,'barcode'=>$product->barcode];
            $this->movementValue($data['currency'],$item['qty']*$item['cost']);
            $query->increment('stock',$item['qty'],['revision'=>DB::raw('revision + 1')]);
        }
        abort_if($request->integer('unpaid') > $total,422);
        $id = DB::table('purchases')->insertGetId([
            'unpaid'=>$request->integer('unpaid'),
            'tenant_id'=>$branch->tenant_id,'branch_id'=>$branch->id,'supplier_id'=>$supplier->id,
            'supplier_name'=>$supplier->name,'actor_id'=>$request->user()->id,'actor'=>$request->user()->name,
            'invoice'=>$data['invoice'],'total'=>$total,'currency'=>$data['currency'],
            'lines'=>json_encode($lines,JSON_THROW_ON_ERROR),
        ]);

        return response()->json(['id'=>$id,'duplicate'=>false]);
    }
}
