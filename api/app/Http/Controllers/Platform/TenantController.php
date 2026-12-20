<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Services\PlatformGateway;
use App\Support\SessionIdentity;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TenantController extends Controller
{
    public function __construct(private readonly PlatformGateway $gateway) {}

    public function index(Request $request): JsonResponse
    {
        $actor = SessionIdentity::userId($request);
        if ($actor === null) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        try {
            $this->gateway->authorize($actor);
            $this->gateway->audit($actor, 'tenants.index', 'tenant');
        } catch (AuthorizationException) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        return response()->json([
            'user' => $request->user()->only(['id', 'name']),
            'branches' => DB::table('branches')->orderBy('name')->get(['id', 'name', 'tenant_id', 'status']),
            'tenants' => DB::table('tenants')->orderBy('name')->get(['id', 'name', 'slug', 'status']),
        ]);
    }
}
