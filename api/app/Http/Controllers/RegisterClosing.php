<?php

namespace App\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

trait RegisterClosing
{
    private function closingMovements(string $branch, string $day, string $currency): array
    {
        $start = CarbonImmutable::createFromFormat('!Y-m-d',$day,'Asia/Bangkok');
        $from = $start->utc();
        $to = $start->addDay()->utc();
        $params = [$branch,$currency,$from,$to];
        $events = DB::select(<<<'SQL'
            SELECT kind, sum(amount)::bigint AS amount FROM (
                SELECT payment_method AS kind,
                    CASE WHEN payment_method='cash' THEN least(cash,total) ELSE transferred END AS amount
                FROM sales WHERE branch_id=? AND currency=? AND created_at>=? AND created_at<?
                UNION ALL
                SELECT CASE WHEN a.kind='refund' THEN 'refund_' || s.payment_method ELSE a.kind END, a.amount
                FROM account_entries a LEFT JOIN sales s ON s.id=a.sale_id
                WHERE a.branch_id=? AND a.currency=? AND a.created_at>=? AND a.created_at<?
                UNION ALL
                SELECT 'purchases', total-unpaid FROM purchases
                WHERE branch_id=? AND currency=? AND created_at>=? AND created_at<?
                UNION ALL
                SELECT 'supplier_refunds', refund FROM purchase_returns
                WHERE branch_id=? AND currency=? AND created_at>=? AND created_at<?
            ) AS events GROUP BY kind
        SQL,[...$params,...$params,...$params,...$params]);
        $totals = array_fill_keys(
            ['cash','qr','bank','refund_cash','refund_qr','refund_bank','collection','payment','expense','purchases','supplier_refunds'],
            0,
        );
        foreach ($events as $event) {
            $totals[$event->kind] = $event->amount;
        }
        return $totals;
    }

    private function closingData(Request $request): array
    {
        $data = $request->validate(['day'=>'required|date_format:Y-m-d','currency'=>'required|in:MMK,THB,USD']);
        abort_if($data['day'] > now('Asia/Bangkok')->toDateString(),422);
        return $data;
    }

    public function closing(Request $request): JsonResponse
    {
        $branch = $this->branch($request,'purchasing');
        $data = $this->closingData($request);
        $totals = $this->closingMovements($branch->id,$data['day'],$data['currency']);
        $history = DB::table('register_closings')->where('branch_id',$branch->id)->where($data)
            ->orderByDesc('id')->limit(10)->get(['id','actor','opening','adjustment','counted','expected','note','created_at','movements']);
        foreach ($history as $entry) {
            $entry->changed = json_decode($entry->movements,true,512,JSON_THROW_ON_ERROR) != $totals;
            unset($entry->movements);
        }
        return response()->json(['totals'=>$totals,'token'=>hash('sha256',json_encode($totals,JSON_THROW_ON_ERROR)),'history'=>$history]);
    }

    public function saveClosing(Request $request): JsonResponse
    {
        $branch = $this->branch($request,'purchasing');
        $selection = $this->closingData($request);
        $data = $request->validate([
            'request_id'=>'required|uuid','token'=>'required|size:64|alpha_num:ascii','note'=>'nullable|string|max:200',
            'opening'=>'required|integer|min:0|max:99999999999999',
            'adjustment'=>'required|integer|between:-99999999999999,99999999999999',
            'counted'=>'required|integer|min:0|max:99999999999999',
        ]);
        abort_if((int) $data['adjustment'] !== 0 && empty($data['note']),422);
        DB::select('select pg_advisory_xact_lock(hashtextextended(?,0))', [$branch->id]);
        $prior = DB::table('register_closings')->where('branch_id',$branch->id)->where('request_id',$data['request_id'])->first();
        if ($prior) {
            abort_unless($prior->actor_id === $request->user()->id && $prior->day === $selection['day']
                && $prior->currency === $selection['currency'] && $prior->opening === (int) $data['opening']
                && $prior->counted === (int) $data['counted'] && $prior->adjustment === (int) $data['adjustment']
                && $prior->note === ($data['note'] ?? ''),409);
            return response()->json(['id'=>$prior->id]);
        }
        $totals = $this->closingMovements($branch->id,$selection['day'],$selection['currency']);
        $encoded = json_encode($totals,JSON_THROW_ON_ERROR);
        abort_unless(hash_equals(hash('sha256',$encoded),$data['token']),409);
        $id = DB::table('register_closings')->insertGetId($selection+[
            'request_id'=>$data['request_id'],'branch_id'=>$branch->id,'tenant_id'=>$branch->tenant_id,
            'actor_id'=>$request->user()->id,'actor'=>$request->user()->name,
            'opening'=>$data['opening'],'counted'=>$data['counted'],'adjustment'=>$data['adjustment'],
            'note'=>$data['note'] ?? '','expected'=>$data['opening']+$totals['cash']-$totals['refund_cash']+$data['adjustment'],
            'movements'=>$encoded,
        ]);
        return response()->json(['id'=>$id]);
    }
}
