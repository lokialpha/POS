<?php

namespace App\Http\Controllers;

use App\Services\PlatformGateway;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class RegisterController extends Controller
{
    use Purchasing, Accounts, RegisterClosing, StockOperations, CashierShifts, SalesDetails;

    private function branch(Request $request, string $action): object
    {
        $id = $request->validate(['branch' => 'required|uuid'])['branch'];
        if (config('app.role') === 'platform') {
            $gateway = app(PlatformGateway::class);
            $gateway->authorize($request->user()->id);
            $gateway->audit($request->user()->id, $action, 'branch', $id);
        }
        $role = config('app.role') === 'platform' ? 'platform' : DB::selectOne('select app.business_role() as role')->role;
        $allowed = match ($action) {
            'checkout', 'checkout.lookup' => ['cashier', 'staff'],
            'product.save' => ['platform', 'owner', 'manager', 'warehouse'],
            'settings' => ['owner'],
            'purchasing' => ['owner', 'manager'],
            'branch.manage' => ['platform', 'owner'],
            'sales.history' => ['platform', 'owner', 'manager', 'cashier', 'staff'],
            'register.view' => ['platform', 'owner', 'manager', 'warehouse', 'cashier', 'staff'],
            default => [],
        };
        abort_unless(in_array($role, $allowed, true), 403);
        $branch = DB::table('branches as b')->join('tenants as t', 't.id', '=', 'b.tenant_id')
            ->where('b.id', $id)->where('t.status', 'active')->where('b.status', 'active')
            ->first(['b.id', 'b.tenant_id']);
        abort_unless($branch, 403);
        $branch->role = $role;
        if ($action !== 'branch.manage') {
            DB::select('select set_config(?, ?, true)', ['app.branch_id', $branch->id]);
        }

        return $branch;
    }

    private function profile(object $branch): ?object
    {
        return DB::table('receipt_profiles')->where('branch_id', $branch->id)->orderByDesc('id')->first();
    }

    public function settings(Request $request): JsonResponse
    {
        $branch = $this->branch($request, 'settings');
        $data = $request->validate([
            'name' => 'required|string|max:100', 'phone' => 'nullable|string|max:40',
            'address' => 'nullable|string|max:200', 'footer' => 'nullable|string|max:160',
            'logo' => 'nullable|string|max:44000', 'currency' => 'required|in:MMK,THB,USD',
        ]);
        if (! empty($data['logo'])) {
            abort_unless(preg_match('#^data:image/(png|jpeg);base64,(.+)$#D', $data['logo'], $parts), 422);
            $bytes = base64_decode($parts[2], true);
            $info = $bytes ? @getimagesizefromstring($bytes) : false;
            abort_unless($info && $info['mime'] === 'image/'.$parts[1] && $info[0] <= 512 && $info[1] <= 512, 422);
        }
        DB::select('select pg_advisory_xact_lock(hashtextextended(?,0))', [$branch->id]);
        $old = $this->profile($branch);
        abort_unless($request->input('profile_id') === $old?->id, 409);
        if (($old?->currency ?? 'MMK') !== $data['currency']) {
            abort_if($this->openShifts($branch->id)->exists(),409);
            $prices = $request->validate([
                'prices' => 'present|array|list', 'prices.*.id' => 'required|uuid|distinct:ignore_case',
                'prices.*.price' => 'required|integer|min:1|max:100000000',
                'prices.*.revision' => 'required|integer|min:1',
            ])['prices'];
            $products = DB::table('products')->where('branch_id', $branch->id);
            abort_unless(count($prices) === $products->count(), 409);
            foreach ($prices as $row) {
                abort_unless((clone $products)->where('id', $row['id'])->where('revision', $row['revision'])
                    ->update(['price' => $row['price'], 'revision' => DB::raw('revision + 1')]), 409);
            }
        }
        DB::table('receipt_profiles')->insert($data + [
            'actor_id' => $request->user()->id, 'tenant_id' => $branch->tenant_id, 'branch_id' => $branch->id,
        ]);

        return response()->json(['ok' => true]);
    }

    public function index(Request $request): JsonResponse
    {
        $branch = $this->branch($request, 'register.view');
        $sales = DB::query()->fromSub($this->salesWithReturns($branch->id),'sales');
        if ($branch->role === 'warehouse') {
            $sales->whereRaw('false');
        }
        $totals = (clone $sales)->whereRaw('returned_gross < total + discount')->where('created_at', '>=', now('Asia/Bangkok')->startOfDay()->utc())
            ->groupBy('currency')->selectRaw('currency, count(*) as orders, sum(total-returned_value)::bigint as revenue,
                sum(greatest(0,least(cash,total-returned_value)))::bigint as cash,
                sum(case when payment_method=\'qr\' then transferred-coalesce(refunded,0) else 0 end)::bigint as qr,
                sum(case when payment_method=\'bank\' then transferred-coalesce(refunded,0) else 0 end)::bigint as bank,
                sum(greatest(0,total-returned_value-cash-transferred))::bigint as credit')->get();
        $today = ['orders' => $totals->sum('orders'), 'totals' => $totals,
            'revenue' => $totals->count() > 1 ? null : $totals->sum('revenue')];
        $recent = $sales->orderByDesc('created_at')->limit(100)
            ->select(['id','lines','total','cash','created_at','currency','profile_id','customer_name','discount','promo','payment_method','payment_ref','transferred'])
            ->addSelect(['refunded','returned_qty','returned_gross'])->get();
        $profiles = DB::table('receipt_profiles')->where('branch_id', $branch->id)
            ->whereIn('id', $recent->pluck('profile_id')->filter()->unique()->values())->get()->keyBy('id');
        $events = DB::table('stock_events')->where('branch_id', $branch->id)
            ->orderByDesc('recorded_at')->limit(100)
            ->get(['id', 'product_name', 'previous', 'remaining', 'actor', 'reason', 'recorded_at']);
        $staff = [];
        if (in_array($branch->role, ['platform', 'owner'], true)) {
            $staff = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
                ->join('roles as r', 'r.id', '=', 'm.role_id')
                ->where('m.tenant_id', $branch->tenant_id)->where('m.branch_id', $branch->id)
                ->get(['m.id', 'u.name', 'm.status', 'r.name as role']);
        }

        return response()->json([
            ...$this->purchasing($branch),
            ...$this->stockRecords($branch),
            ...$this->shiftRecords($branch),
            ...$this->accounts($branch),
            'products' => DB::table('products')->where('branch_id', $branch->id)->orderBy('name')
                ->get(['id','tenant_id','branch_id','name','category','barcode','stock','price','revision','photo_version']),
            'sales' => $recent, 'profiles' => $profiles, 'profile' => $this->profile($branch),
            'today' => $today, 'staff' => $staff, 'events' => $events,
        ]);
    }

    public function photo(Request $request): Response
    {
        $branch = $this->branch($request, 'register.view');
        $data = $request->validate(['id'=>'required|uuid','version'=>'required|uuid']);
        $photo = DB::table('products')->where('branch_id',$branch->id)->where('id',$data['id'])
            ->where('photo_version',$data['version'])->value('photo');
        abort_unless($photo,404);
        [$type,$content] = explode(',', $photo, 2);
        return response(base64_decode($content, true),200,[
            'Content-Type'=>$type === 'data:image/png;base64' ? 'image/png' : 'image/jpeg',
            'Cache-Control'=>'private, max-age=300',
            'X-Content-Type-Options'=>'nosniff',
        ]);
    }

    public function product(Request $request): JsonResponse
    {
        $branch = $this->branch($request, 'product.save');
        $data = $request->validate([
            'name' => 'required|string|max:100', 'category' => 'required|string|max:60',
            'barcode' => 'required|string|alpha_dash:ascii|max:64',
            'price' => 'required|integer|min:1|max:100000000',
            'stock' => 'required|integer|min:0|max:1000000',
            'photo' => 'sometimes|nullable|string|max:100000',
        ]);
        $data['barcode'] = strtoupper($data['barcode']);
        if (array_key_exists('photo',$data)) {
            abort_if($branch->role === 'warehouse',403);
            if ($data['photo'] !== null) {
                abort_unless(preg_match('#^data:image/(png|jpeg);base64,(.+)$#D', $data['photo'],$parts),422);
                $bytes = base64_decode($parts[2],true);
                $image = $bytes ? @getimagesizefromstring($bytes) : false;
                abort_unless($image && $image['mime'] === 'image/'.$parts[1] && $image[0] <= 640 && $image[1] <= 640,422);
                $data['photo'] = 'data:image/'.$parts[1].';base64,'.base64_encode($bytes);
            }
            $data['photo_version'] = $data['photo'] === null ? null : (string) Str::uuid();
        }
        $request->validate(['id' => 'sometimes|uuid', 'revision' => 'required_with:id|integer|min:1']);
        DB::select('select pg_advisory_xact_lock(hashtextextended(?,0))', [$branch->id]);
        abort_unless($request->input('currency', 'MMK') === ($this->profile($branch)?->currency ?? 'MMK'), 409);
        $query = DB::table('products')->where('branch_id', $branch->id);
        $id = $request->input('id');
        $request->validate(['note' => 'nullable|string|max:120']);
        DB::select('select set_config(?, ?, true)', ['app.stock_note', $request->input('note') ?: 'Stock count']);
        if ($branch->role === 'warehouse') {
            abort_unless($id, 403);
            $old = (clone $query)->where('id', $id)->first();
            abort_unless($old && $old->name === $data['name'] && $old->category === $data['category']
                && $old->barcode === $data['barcode'] && $old->price === (int) $data['price'], 403);
        }
        abort_if((clone $query)->where('barcode', $data['barcode'])->when($id, fn ($q) => $q->where('id', '<>', $id))->exists(),
            422, 'Barcode already in use.');
        if ($id) {
            abort_unless($query->where('id', $id)->where('revision', $request->integer('revision'))
                ->update($data + ['revision' => DB::raw('revision + 1')]), 409);
        } else {
            DB::table('products')->insert($data + ['branch_id' => $branch->id, 'tenant_id' => $branch->tenant_id]);
        }

        return response()->json(['ok' => true]);
    }

    public function manage(Request $request): JsonResponse
    {
        $branch = $this->branch($request, 'branch.manage');
        if ($request->has('new_code')) {
            abort_unless($branch->role === 'owner', 403);
            $data = $request->validate(['name' => 'required|string|max:100','new_code' => 'required|alpha_dash:ascii|max:24']);
            $created = DB::table('branches')->insertOrIgnore(['name'=>$data['name'], 'code'=>strtoupper($data['new_code']),
                'tenant_id'=>$branch->tenant_id, 'status'=>'active']);
            abort_unless($created, 409);
        } elseif ($request->has('membership')) {
            $data = $request->validate(['membership' => 'required|uuid', 'status' => 'required|in:active,disabled']);
            if ($branch->role === 'owner') {
                abort_unless(DB::table('memberships as m')->join('roles as r', 'r.id', '=', 'm.role_id')
                    ->where('m.id', $data['membership'])->where('m.branch_id', $branch->id)
                    ->whereIn('r.key', ['staff','cashier','manager','warehouse'])->exists(), 403);
            }
            abort_unless(DB::table('memberships')->where('branch_id', $branch->id)->where('id', $data['membership'])
                ->whereIn('status', ['active', 'disabled'])->update(['status' => $data['status'], 'updated_at' => now()]), 404);
        } else {
            $data = $request->validate(['name' => 'required|string|max:100']);
            DB::table('branches')->where('id', $branch->id)->update(['name' => $data['name'], 'updated_at' => now()]);
        }

        return response()->json(['ok' => true]);
    }

    private function salesWithReturns(string $branch)
    {
        return DB::table('sales')->where('branch_id',$branch)->select('sales.*')->selectRaw(<<<'SQL'
            (select sum(amount)::bigint from account_entries where sale_id=sales.id and kind='refund') as refunded,
            coalesce((select sum(coalesce(return_gross,sales.total+sales.discount))::bigint
                from account_entries where sale_id=sales.id and kind='refund'),0) as returned_gross,
            coalesce((select sum(coalesce(return_value,sales.total))::bigint
                from account_entries where sale_id=sales.id and kind='refund'),0) as returned_value,
            (select jsonb_object_agg(product,qty) from (
                select item->>'id' as product,sum((item->>'qty')::integer) as qty
                from account_entries a cross join lateral jsonb_array_elements(a.return_lines) item
                where a.sale_id=sales.id and a.kind='refund' group by item->>'id'
            ) quantities) as returned_qty
        SQL);
    }

    public function history(Request $request): JsonResponse
    {
        $branch = $this->branch($request, 'sales.history');
        $filters = $request->validate([
            'q' => 'sometimes|string|max:100',
            'from' => 'sometimes|date_format:Y-m-d',
            'to' => 'sometimes|date_format:Y-m-d',
            'before' => 'sometimes|uuid',
        ]);
        if (isset($filters['from'], $filters['to'])) {
            abort_if($filters['from'] > $filters['to'], 422);
        }

        $query = DB::query()->fromSub($this->salesWithReturns($branch->id), 'sales');
        if (in_array($branch->role, ['cashier', 'staff'], true)) {
            $query->where('cashier_id', $request->user()->id);
        }
        // Anchor the next page to a visible receipt, even when new sales arrive.
        if (isset($filters['before'])) {
            $anchor = (clone $query)->where('id', $filters['before'])->first(['created_at', 'id']);
            abort_unless($anchor, 422);
            $query->whereRaw('(created_at, id) < (?::timestamptz, ?::uuid)', [$anchor->created_at, $anchor->id]);
        }
        if (isset($filters['from'])) {
            $query->where('created_at', '>=', CarbonImmutable::createFromFormat('!Y-m-d', $filters['from'], 'Asia/Bangkok')->utc());
        }
        if (isset($filters['to'])) {
            $query->where('created_at', '<', CarbonImmutable::createFromFormat('!Y-m-d', $filters['to'], 'Asia/Bangkok')->addDay()->utc());
        }
        if (isset($filters['q'])) {
            $term = $filters['q'];
            $query->where(function ($q) use ($term) {
                $q->whereRaw('strpos(lower(customer_name),lower(?)) > 0', [$term])
                    ->orWhereRaw('strpos(lower(payment_ref),lower(?)) > 0', [$term]);
                $number = ltrim($term, '#');
                if ($number !== '') {
                    $q->orWhereRaw('strpos(id::text,lower(?)) > 0', [$number]);
                }
            });
        }
        $page = $query->orderByDesc('created_at')->orderByDesc('id')->limit(26)->get([
            'id','lines','total','cash','created_at','currency','profile_id','customer_name',
            'discount','promo','payment_method','payment_ref','transferred','refunded','returned_qty','returned_gross',
        ]);
        $sales = $page->take(25);
        $profiles = DB::table('receipt_profiles')->where('branch_id', $branch->id)
            ->whereIn('id', $sales->pluck('profile_id')->filter()->unique()->values())->get()->keyBy('id');
        foreach ($sales as $sale) {
            $sale->profile = $profiles->get($sale->profile_id);
        }

        return response()->json(['sales' => $sales, 'next' => $page->count() > 25 ? $sales->last()->id : null]);
    }

    public function lookup(Request $request): JsonResponse
    {
        $branch = $this->branch($request, 'checkout.lookup');
        $id = $request->validate(['request_id' => 'required|uuid'])['request_id'];
        DB::select('select pg_advisory_xact_lock(hashtextextended(?,0))', [$branch->id]);
        $sale = DB::query()->fromSub($this->salesWithReturns($branch->id),'sales')->where('request_id', $id)
            ->where('cashier_id', $request->user()->id)->select(['id','lines','total','cash','created_at','currency','profile_id','customer_name','discount','promo','payment_method','payment_ref','transferred'])
            ->addSelect(['refunded','returned_qty','returned_gross'])->first();
        if ($sale && $sale->profile_id) {
            $sale->profile = DB::table('receipt_profiles')->where('id', $sale->profile_id)->first();
        }

        return response()->json(['sale' => $sale]);
    }

    public function sell(Request $request): JsonResponse
    {
        $branch = $this->branch($request, 'checkout');
        $data = $request->validate([
            'currency' => 'sometimes|in:MMK,THB,USD', 'request_id' => 'required|uuid', 'cash' => 'required|integer|min:0|max:99999999999999',
            'customer'=>'sometimes|required|uuid','credit'=>'sometimes|boolean','promotion'=>'sometimes|required|uuid',
            'payment_method' => 'sometimes|required|in:cash,qr,bank',
            'payment_ref' => 'required_if:payment_method,qr,bank|string|max:80|regex:/^[a-zA-Z0-9._\\/-]+$/',
            'transferred' => 'required_if:payment_method,qr,bank|integer|min:1|max:99999999999999',
            'verified' => 'accepted_if:payment_method,qr,bank',
            'items' => 'required|array|list|min:1|max:100', 'items.*' => 'array:id,qty,price',
            'items.*.id' => 'required|uuid|distinct:ignore_case', 'items.*.qty' => 'required|integer|min:1|max:9999',
            'items.*.price' => 'required|integer|min:1|max:100000000',
        ]);
        DB::select('select pg_advisory_xact_lock(hashtextextended(?,0))', [$branch->id]);
        $fingerprint = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        $existing = DB::table('sales')->where('branch_id', $branch->id)->where('request_id', $data['request_id'])->first();
        if ($existing) {
            abort_unless($existing->fingerprint === $fingerprint, 409);

            return response()->json(['id' => $existing->id]);
        }
        $profile = $this->profile($branch);
        abort_unless(($data['currency'] ?? 'MMK') === ($profile?->currency ?? 'MMK'), 409);
        DB::select('select set_config(?, ?, true)', ['app.checkout_id', $data['request_id']]);
        $lines = [];
        $total = 0;
        foreach ($data['items'] as $item) {
            $query = DB::table('products')->where('branch_id', $branch->id)->where('id', $item['id']);
            $product = $query->lockForUpdate()->first();
            $qty = (int) $item['qty'];
            abort_unless($product && $product->stock >= $qty && $product->price === (int) $item['price'], 409);
            $total += $product->price * $qty;
            $lines[] = ['id' => $product->id, 'name' => $product->name, 'qty' => $qty, 'price' => $product->price];
            $query->decrement('stock', $qty, ['revision' => DB::raw('revision + 1')]);
        }
        $customer = isset($data['customer']) ? DB::table('customers')->where('branch_id',$branch->id)
            ->where('active',true)->where('id',$data['customer'])->first() : null;
        abort_if(isset($data['customer']) && ! $customer,409);
        $discount = 0;
        $promo = null;
        if (isset($data['promotion'])) {
            $promo = DB::table('promotions')->where('branch_id',$branch->id)->where('active',true)
                ->where('id',$data['promotion'])->first();
            abort_unless($promo,409);
            $discount = intdiv($total*$promo->percent+50,100);
            $total -= $discount;
        }
        $method = $data['payment_method'] ?? 'cash';
        abort_if($total < 1, 422);
        if ($method === 'cash') {
            abort_if(isset($data['payment_ref']) || isset($data['transferred']), 422);
            abort_if($data['cash'] < $total && (! $customer || ! $request->boolean('credit')), 422);
        } else {
            abort_unless($request->boolean('verified') && ! $request->boolean('credit')
                && (int) $data['cash'] === 0 && (int) $data['transferred'] === $total, 422);
        }
        // A duplicate transfer can belong to another cashier outside the current session's read scope.
        $id = (string) \Illuminate\Support\Str::uuid7();
        $shift = $this->openShifts($branch->id)->where('sh.actor_id',$request->user()->id)->first();
        abort_if($shift && $shift->currency !== ($profile?->currency ?? 'MMK'),409);
        $created = DB::table('sales')->insertOrIgnore([
            'shift_id' => $shift?->id,
            'id' => $id, 'payment_method' => $method, 'payment_ref' => $data['payment_ref'] ?? null,
            'transferred' => $data['transferred'] ?? 0,
            'branch_id' => $branch->id, 'tenant_id' => $branch->tenant_id, 'cashier_id' => $request->user()->id,
            'customer_id'=>$customer?->id,'customer_name'=>$customer?->name,'discount'=>$discount,'promo'=>$promo?->code,
            'total' => $total, 'cash' => $data['cash'], 'request_id' => $data['request_id'],
            'currency' => $profile?->currency ?? 'MMK', 'profile_id' => $profile?->id,
            'fingerprint' => $fingerprint, 'lines' => json_encode($lines, JSON_THROW_ON_ERROR),
        ]);

        abort_unless($created, 409);

        return response()->json(['id' => $id]);
    }
}
