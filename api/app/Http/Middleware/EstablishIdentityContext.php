<?php

namespace App\Http\Middleware;

use App\Support\SessionIdentity;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EstablishIdentityContext
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $userId = SessionIdentity::userId($request);
        if ($userId === null || preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $userId,
        ) !== 1) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        DB::beginTransaction();

        try {
            DB::select('select set_config(?, ?, true)', ['app.user_id', $userId]);

            if (config('app.role') === 'platform') {
                $allowed = DB::selectOne(
                    'select app.platform_admin_active(?::uuid) as ok',
                    [$userId],
                );
                if (! ($allowed->ok ?? false)) {
                    DB::rollBack();
                    $request->session()->invalidate();
                    $request->session()->regenerateToken();

                    return response()->json(['message' => 'Unauthenticated.'], 401);
                }
            }

            $account = DB::table('users')->where('id', $userId)->where('status', 'active')
                ->first(['credential_version', 'change_required']);
            if (! $account || $account->credential_version !== $request->session()->get('credential_version', 0)) {
                DB::rollBack();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return response()->json(['message' => 'Unauthenticated.'], 401);
            }

            if ($account->change_required && ! $request->is('api/v1/me', 'api/v1/password', 'api/v1/logout')) {
                DB::rollBack();

                return response()->json(['message' => 'Change password first.'], 403);
            }

            $membershipId = $request->session()->get('auth_membership_id');
            if (is_string($membershipId) && $membershipId !== '') {
                $membership = DB::selectOne(
                    'select tenant_id, branch_id, status from memberships where id = ? and user_id = ?',
                    [$membershipId, $userId],
                );

                if ($membership === null || $membership->status !== 'active') {
                    DB::rollBack();
                    $request->session()->invalidate();
                    $request->session()->regenerateToken();

                    return response()->json(['message' => 'Unauthenticated.'], 401);
                }

                DB::select('select set_config(?, ?, true)', ['app.tenant_id', $membership->tenant_id]);
                if ($membership->branch_id !== null) {
                    DB::select('select set_config(?, ?, true)', ['app.branch_id', $membership->branch_id]);
                }
            }

            $response = $next($request);
            if ($response->isSuccessful() || $response->isRedirection()) {
                DB::commit();
            } else {
                DB::rollBack();
            }

            return $response;
        } catch (\Throwable $exception) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            throw $exception;
        }
    }
}
