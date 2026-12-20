<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

trait CashierShifts
{
    private function openShifts(string $branch)
    {
        return DB::table('cashier_shifts as sh')->where('sh.branch_id',$branch)
            ->whereNotExists(fn ($query) => $query->from('shift_closes as c')->whereColumn('c.shift_id','sh.id'));
    }

    private function shiftRecords(object $branch): array
    {
        if (! in_array($branch->role,['owner','manager','cashier','staff'],true)) {
            return [];
        }
        // Shift rows are limited to the current user for cashiers by branch RLS.
        $rows = DB::table('cashier_shifts as sh')->leftJoin('shift_closes as c','sh.id','=','c.shift_id')
            ->where('sh.branch_id',$branch->id)->orderByRaw('c.shift_id is null desc, sh.id desc')->limit(100)
            ->select(['sh.id','sh.actor','sh.created_at','sh.currency','sh.opening','c.counted','c.expected',
                'c.note','c.adjustment','c.created_at as closed_at'])
            ->selectRaw("(select count(*) from sales where shift_id=sh.id) as orders,
                (select coalesce(sum(least(cash,total)),0)::bigint from sales where shift_id=sh.id and payment_method='cash') as cash,
                (select coalesce(sum(transferred),0)::bigint from sales where shift_id=sh.id) as digital")
            ->get();
        return ['shifts'=>$rows];
    }

    public function saveShift(Request $request): JsonResponse
    {
        $branch = $this->branch($request,'checkout');
        $base = $this->actor($request,$branch);
        $data = $request->validate(['currency'=>'required|in:MMK,USD,THB','request_id'=>'required|uuid']);
        $closing = $request->has('shift_id');
        $this->lockBranches($branch->id);
        $open = $this->openShifts($branch->id)->where('sh.actor_id',$base['actor_id'])->first();
        if (! $closing) {
            $data += $base + $request->validate(['opening'=>'required|integer|between:0,99999999999999']);
            if ($duplicate = $this->replay('cashier_shifts',$data)) {
                return $duplicate;
            }
            abort_if($open || ($this->profile($branch)?->currency ?? 'MMK') !== $data['currency'],409);
            return response()->json(['id'=>DB::table('cashier_shifts')->insertGetId($data)]);
        }

        unset($base['actor']);
        $data += $base + $request->validate([
            'shift_id'=>'required|uuid','counted'=>'required|integer|between:0,99999999999999',
            'adjustment'=>'required|integer|between:-99999999999999,99999999999999',
            'note'=>'nullable|string|max:160',
        ]);
        $data['note'] ??= '';
        $request->validate(['orders'=>'required|integer|min:0']);
        if ($duplicate = $this->replay('shift_closes',$data)) {
            return $duplicate;
        }
        abort_unless($open && $open->id === $data['shift_id'] && $open->currency === $data['currency'],409);
        $totals = DB::table('sales')->where('shift_id',$open->id)
            ->selectRaw("count(*) as orders, coalesce(sum(least(cash,total)) filter(where payment_method='cash'),0)::bigint as cash")
            ->first();
        abort_unless($totals->orders === $request->integer('orders'),409);
        $data['expected'] = $open->opening + $totals->cash + $data['adjustment'];
        abort_if(($data['expected'] !== (int) $data['counted'] || (int) $data['adjustment'] !== 0) && $data['note'] === '',422);
        DB::table('shift_closes')->insert($data);
        return response()->json(['id'=>$open->id]);
    }
}
