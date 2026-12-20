<?php

namespace App\Http\Controllers;

use App\Http\Resources\UserResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MeController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user === null) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $tenant = DB::table('tenants')->first(['id', 'name']);

        return response()->json([
            'change_required' => (bool) $user->change_required,
            'user' => new UserResource($user),
            'tenant_id' => $tenant->id ?? null,
            'role' => $tenant ? DB::selectOne('select app.business_role() as role')->role : null,
            'tenant_name' => $tenant->name ?? null,
            'memberships' => $tenant ? [] : DB::table('memberships')->where('user_id', $user->id)
                ->where('status', 'active')->get(['id', 'tenant_id']),
        ]);
    }
}
