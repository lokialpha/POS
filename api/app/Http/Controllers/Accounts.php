<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

trait Accounts
{
    private function balances(object $branch, string $kind)
    {
        $sales = $kind === 'collection';
        $query = DB::table($sales ? 'sales as d' : 'purchases as d')->where('d.branch_id',$branch->id);
        $key = $sales ? 'sale_id' : 'purchase_id';
        $base = $sales ? 'greatest(0,d.total - least(d.cash+d.transferred,d.total)
            - coalesce((select sum(coalesce(e.return_value,d.total)-e.amount) from account_entries e
                where e.sale_id=d.id and e.kind=\'refund\'),0))' : 'd.unpaid - coalesce((select sum(credit) from purchase_returns where purchase_id=d.id),0)';
        $query->select(['d.id','d.currency','d.created_at','d.total'])
            ->selectRaw("greatest(0,$base - coalesce((select sum(amount) from account_entries e where e.$key=d.id and kind=?),0))::bigint as due",[$kind]);
        if ($sales) {
            $query->addSelect(['d.customer_name as party','d.customer_id'])
                ->whereRaw("not exists(select 1 from account_entries e where e.sale_id=d.id and kind='refund' and e.return_lines is null)");
        } else {
            $query->addSelect(['d.supplier_name as party','d.invoice','d.supplier_id']);
        }

        return $query;
    }

    private function accounts(object $branch): array
    {
        if (in_array($branch->role,['platform','warehouse'],true)) {
            return [];
        }
        $options = [
            'customers'=>DB::table('customers')->where('branch_id',$branch->id)->orderBy('name')->get(['id','name','phone','active','revision']),
            'promotions'=>DB::table('promotions')->where('branch_id',$branch->id)->orderBy('code')->get(['id','code','percent','active']),
        ];
        if (! in_array($branch->role,['owner','manager'],true)) {
            return $options;
        }
        foreach (['collection','payment'] as $kind) {
            $options[$kind] = DB::query()->fromSub($this->balances($branch,$kind),'balances')
                ->where('due','>',0)->orderBy('created_at')->get();
        }
        $options['entries'] = DB::table('account_entries')->where('branch_id',$branch->id)
            ->orderByDesc('id')->limit(100)->get(['id','kind','note','currency','amount','actor','created_at','sale_id','purchase_id']);

        return $options;
    }

    public function accountsWrite(Request $request): JsonResponse
    {
        $branch = $this->branch($request,'purchasing');
        $kind = $request->validate(['kind'=>'required|in:customer,promotion,collection,payment,refund,expense'])['kind'];
        DB::select('select pg_advisory_xact_lock(hashtextextended(?,0))',[$branch->id]);
        $scope = ['branch_id'=>$branch->id,'tenant_id'=>$branch->tenant_id];
        if ($kind === 'customer') {
            $data = $request->validate(['name'=>'required|string|max:100','phone'=>'required|string|regex:/^\+?[0-9]{5,20}$/',
                'active'=>'required|boolean']);
            $request->validate(['id'=>'sometimes|required|uuid','revision'=>'required_with:id|integer|min:1']);
            $id = $request->input('id');
            $q = DB::table('customers')->where($scope);
            abort_if((clone $q)->where('phone',$data['phone'])->when($id,fn($q)=>$q->where('id','<>',$id))->exists(),422);
            if ($id) {
                abort_unless($q->where('id',$id)->where('revision',$request->integer('revision'))
                    ->update($data+['revision'=>DB::raw('revision+1')]),409);
            } else {
                $id = DB::table('customers')->insertGetId($data+$scope);
            }
            return response()->json(['id'=>$id]);
        }
        if ($kind === 'promotion') {
            if ($request->has('id')) {
                $data = $request->validate(['id'=>'required|uuid','active'=>'required|boolean']);
                abort_unless(DB::table('promotions')->where($scope)->where('id',$data['id'])->update(['active'=>$data['active']]),409);
            } else {
                $data = $request->validate(['code'=>'required|alpha_dash:ascii|max:32','percent'=>'required|integer|min:1|max:99']);
                $data['code'] = strtoupper($data['code']);
                abort_unless(DB::table('promotions')->insertOrIgnore($scope+$data),422);
            }
            return response()->json(['ok'=>true]);
        }
        $entry = $request->validate(['amount'=>'required|integer|min:0|max:999999999999999',
            'currency'=>'required|in:MMK,THB,USD','note'=>'required|string|max:100']);
        $entry += $scope + ['kind'=>$kind,'actor_id'=>$request->user()->id,'actor'=>$request->user()->name];
        abort_if($kind !== 'refund' && $entry['amount'] < 1,422);
        if ($kind === 'expense') {
            abort_unless($entry['currency'] === ($this->profile($branch)?->currency ?? 'MMK'),409);
            abort_if(DB::table('account_entries')->where($scope)->where('kind','expense')->whereRaw('lower(note)=lower(?)',[$entry['note']])->exists(),409);
        } else {
            $id = $request->validate(['id'=>'required|uuid'])['id'];
            $row = $this->balances($branch,$kind === 'payment' ? 'payment' : 'collection')->where('d.id',$id)->first();
            abort_unless($row && $entry['currency'] === $row->currency,409);
            $entry[$kind === 'payment' ? 'purchase_id' : 'sale_id'] = $id;
            if ($kind === 'refund') {
                $entry += $this->returnItems($request, $branch, $scope, $row);
            } else {
                abort_unless($request->integer('expected') === $row->due && $entry['amount'] <= $row->due,409);
            }
        }
        return response()->json(['id'=>DB::table('account_entries')->insertGetId($entry)]);
    }

    private function returnItems(Request $request, object $branch, array $scope, object $balance): array
    {
        $data = $request->validate([
            'items' => 'sometimes|required|array|list|min:1|max:100',
            'items.*' => 'array:id,qty',
            'items.*.id' => 'required|uuid|distinct:ignore_case',
            'items.*.qty' => 'required|integer|min:1|max:9999',
            'expected_gross' => 'required_with:items|integer|min:0',
        ]);
        $sale = DB::table('sales')->where($scope)->where('id',$balance->id)->first();
        $lines = collect(json_decode($sale->lines,true,512,JSON_THROW_ON_ERROR))->keyBy('id');
        $gross = $sale->total + $sale->discount;
        $previous = DB::table('account_entries')->where('sale_id',$sale->id)->where('kind','refund')
            ->get(['return_lines','return_gross','return_value','return_cost']);
        abort_if($previous->contains(fn ($entry) => $entry->return_lines === null),409);
        $priorGross = $previous->sum('return_gross');
        abort_unless($priorGross < $gross && (int) ($data['expected_gross'] ?? 0) === $priorGross,409);
        $items = $data['items'] ?? $lines->map(fn ($line) => ['id'=>$line['id'],'qty'=>$line['qty']])->values()->all();
        $used = [];
        foreach ($previous as $entry) {
            foreach (json_decode($entry->return_lines,true,512,JSON_THROW_ON_ERROR) as $line) {
                $used[$line['id']] = ($used[$line['id']] ?? 0) + $line['qty'];
            }
        }
        $returnedGross = 0;
        foreach ($items as &$item) {
            $item = ['id'=>strtolower($item['id']),'qty'=>(int) $item['qty']];
            $line = $lines->get($item['id']);
            abort_unless($line && ($used[$item['id']] ?? 0)+$item['qty'] <= $line['qty'],409);
            $returnedGross += $item['qty']*$line['price'];
        }
        unset($item);
        $snapshot = DB::table('sale_costs')->where('sale_id',$sale->id)->first();
        $cost = $snapshot?->cost;
        $lineCosts = isset($snapshot->line_costs) ? json_decode($snapshot->line_costs,true,512,JSON_THROW_ON_ERROR) : null;
        $allocated = DB::selectOne('select
            round(?::numeric * ?::numeric / ?::numeric)::bigint as value,
            round(?::numeric * ?::numeric / ?::numeric)::bigint as cost',
            [$priorGross+$returnedGross,$sale->total,$gross,$priorGross+$returnedGross,$cost,$gross]);
        $value = $allocated->value - $previous->sum('return_value');
        $refund = max(0,$value-$balance->due);
        abort_unless($request->integer('amount') === $refund,409);
        if ($sale->payment_method !== 'cash' && $refund > 0) {
            $request->validate(['confirmed_refund' => 'required|integer|min:1']);
            abort_unless($request->integer('confirmed_refund') === $refund, 409);
        }
        DB::select('select set_config(?, ?, true)',['app.stock_note','Return · '.substr($sale->id,-8)]);
        // Old receipts only have an aggregate. New receipts reverse the original
        // product costs, with cumulative rounding so split returns reconcile.
        $reversed = $lineCosts === null
            ? ($allocated->cost === null ? null : $allocated->cost-$previous->sum('return_cost'))
            : 0;
        $currentUnit = $this->profile($branch)?->currency ?? 'MMK';
        foreach ($items as $item) {
            $id = $item['id'];
            $original = $lines->get($id);
            $priorQty = $used[$id] ?? 0;
            $lineCost = $lineCosts[$id] ?? null;
            $portion = $lineCost === null ? null : DB::selectOne(
                'select (round(?::numeric * ? / ?) - round(?::numeric * ? / ?))::bigint as amount',
                [$lineCost,$priorQty+$item['qty'],$original['qty'],$lineCost,$priorQty,$original['qty']]
            )->amount;
            if ($lineCosts !== null) {
                $reversed = $reversed === null || $portion === null ? null : $reversed+$portion;
            }
            $this->movementValue($currentUnit,$sale->currency === $currentUnit ? $portion : null);
            abort_unless(DB::table('products')->where($scope)->where('id',$item['id'])
                ->where('stock','<=',1000000-$item['qty'])->increment('stock',$item['qty'],['revision'=>DB::raw('revision+1')]),409);
        }

        return [
            'return_lines'=>json_encode($items,JSON_THROW_ON_ERROR), 'return_gross'=>$returnedGross,
            'return_value'=>$value, 'return_cost'=>$reversed,
        ];
    }

    public function report(Request $request): JsonResponse
    {
        $branch = $this->branch($request,'purchasing');
        $day = $request->validate(['day'=>'required|date_format:Y-m-d','period'=>'required|in:day,month']);
        $from = \Carbon\CarbonImmutable::parse($day['day'],'Asia/Bangkok');
        $month = $day['period'] === 'month';
        $from = $month ? $from->startOfMonth() : $from;
        $until = $month ? $from->addMonth() : $from->addDay();
        $rows = DB::select(<<<'SQL'
            WITH events AS (
                SELECT s.currency,s.created_at,s.total AS net,c.cost,0 AS expense,0 AS returned,0 AS variance
                FROM sales s LEFT JOIN sale_costs c ON c.sale_id=s.id WHERE s.branch_id=?
                UNION ALL
                SELECT a.currency,a.created_at,-coalesce(a.return_value,s.total),
                    -case when a.return_lines is null then c.cost else a.return_cost end,0,coalesce(a.return_value,s.total),0
                FROM account_entries a JOIN sales s ON s.id=a.sale_id LEFT JOIN sale_costs c ON c.sale_id=s.id
                WHERE a.branch_id=? AND a.kind='refund'
                UNION ALL
                SELECT currency,created_at,0,0,amount,0,0 FROM account_entries WHERE branch_id=? AND kind='expense'
                UNION ALL
                SELECT currency,created_at,0,0,0,0,variance FROM purchase_returns WHERE branch_id=?
            )
            SELECT currency,sum(net)::bigint AS net,sum(returned)::bigint AS returned,
                sum(expense)::bigint AS expenses, count(*) FILTER (WHERE cost IS NULL OR variance IS NULL) AS missing,
                CASE WHEN count(variance)=count(*) THEN sum(variance)::bigint END AS variance,
                CASE WHEN count(cost)=count(*) THEN sum(cost)::bigint END AS cost,
                CASE WHEN count(cost)=count(*) AND count(variance)=count(*) THEN sum(net-cost-expense+variance)::bigint END AS profit
            FROM events WHERE created_at>=? AND created_at<? GROUP BY currency ORDER BY currency
        SQL,[$branch->id,$branch->id,$branch->id,$branch->id,$from->utc(),$until->utc()]);

        $details = $request->boolean('details') ? $this->salesDetails($branch->id,$from->utc(),$until->utc()) : [];
        return response()->json(['rows'=>$rows]+$details);
    }
}
