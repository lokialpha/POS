<?php

namespace App\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

trait SalesDetails
{
    private function salesDetails(string $branch, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $receipts = $this->salesWithReturns($branch)->where('created_at','>=',$from)->where('created_at','<',$until);
        $methods = DB::query()->fromSub(clone $receipts,'s')
            ->selectRaw('currency, payment_method, count(*) as orders, sum(total)::bigint as sold,
                sum(returned_value)::bigint as returned, sum(total-returned_value)::bigint as net')
            ->groupBy('currency','payment_method')->orderBy('currency')->orderBy('payment_method')->get();

        // Item and tender breakdowns use the same receipt cohort. Allocate each
        // receipt's remaining net across its unreturned units without rounding drift.
        $sql = <<<'SQL'
            , items AS (
                SELECT s.id,s.currency,s.created_at, entry.ord, entry.line->>'id' AS product_id,
                    entry.line->>'name' AS name, (entry.line->>'price')::bigint AS price,
                    (entry.line->>'qty')::int AS qty,
                    coalesce((s.returned_qty->>(entry.line->>'id'))::int,0) AS back,
                    (c.line_costs->>(entry.line->>'id'))::bigint AS original_cost,
                    s.total-s.returned_value AS net, s.total+s.discount-s.returned_gross AS gross
                FROM receipts s LEFT JOIN sale_costs c ON s.id=c.sale_id
                CROSS JOIN LATERAL jsonb_array_elements(s.lines) WITH ORDINALITY AS entry(line,ord)
                WHERE s.total+s.discount > s.returned_gross
            ), cumulative AS (
                SELECT *,sum(price*(qty-back)) OVER (PARTITION BY id ORDER BY ord) AS running
                FROM items WHERE qty>back
            ), allocated AS (
                SELECT *,round(net*running/gross)-round(net*(running-price*(qty-back))/gross) AS revenue,
                    original_cost-round(original_cost::numeric*back/qty) AS cost
                FROM cumulative
            )
            SELECT product_id,currency,(array_agg(name ORDER BY created_at DESC,id DESC))[1] AS name,
                sum(qty-back)::bigint AS units, sum(revenue)::bigint AS net,
                CASE WHEN count(cost)=count(*) THEN sum(cost)::bigint END AS cost
            FROM allocated GROUP BY product_id,currency ORDER BY currency,net DESC,product_id
        SQL;
        $products = DB::select('WITH receipts AS ('.$receipts->toSql().')'.$sql,$receipts->getBindings());

        return ['methods'=>$methods,'items'=>$products];
    }
}
