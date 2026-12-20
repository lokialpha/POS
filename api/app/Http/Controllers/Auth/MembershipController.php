<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Support\SessionIdentity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MembershipController extends Controller
{
    public function select(Request $request): JsonResponse
    {
        $userId = SessionIdentity::userId($request);
        $membershipId = (string) $request->input('membership_id');
        $membership = DB::selectOne(
            'select id, tenant_id, branch_id, status from memberships where id = ? and user_id = ?',
            [$membershipId, $userId],
        );

        if ($membership === null || $membership->status !== 'active') {
            return response()->json(['message' => 'Membership is not available.'], 403);
        }

        $request->session()->put('auth_membership_id', $membership->id);
        DB::select('select set_config(?, ?, true)', ['app.tenant_id', $membership->tenant_id]);
        if ($membership->branch_id !== null) {
            DB::select('select set_config(?, ?, true)', ['app.branch_id', $membership->branch_id]);
        } else {
            DB::select("select set_config('app.branch_id', '', true)");
        }

        return response()->json([
            'membership_id' => $membership->id,
            'tenant_id' => $membership->tenant_id,
            'branch_id' => $membership->branch_id,
        ]);
    }
}
