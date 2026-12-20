<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\EmailDirectory;
use App\Services\LoginVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class LoginController extends Controller
{
    public function __construct(
        private readonly LoginVerifier $verifier,
        private readonly EmailDirectory $emails,
    ) {}

    public function store(Request $request): JsonResponse
    {
        if (! $request->hasSession()) {
            return response()->json(['message' => 'Browser session required.'], 401);
        }

        $email = strtolower(trim((string) $request->input('email')));
        $password = (string) $request->input('password');
        $result = $this->verifier->verify($email, $password);

        if (! $result['ok'] || $result['email'] === null) {
            return response()->json(
                ['message' => $result['status'] === 429 ? 'Too many attempts.' : 'Invalid credentials.'],
                $result['status'] === 429 ? 429 : 401,
            );
        }

        DB::beginTransaction();

        try {
            $userId = $this->emails->userIdForVerifiedEmail($result['email']);
            if ($userId === null) {
                DB::rollBack();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return response()->json(['message' => 'Invalid credentials.'], 401);
            }

            DB::select('select set_config(?, ?, true)', ['app.user_id', $userId]);
            $memberships = DB::select(
                'select id, tenant_id, branch_id from memberships where user_id = ? and status = ?',
                [$userId, 'active'],
            );

            if ($memberships === []) {
                DB::rollBack();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return response()->json(['message' => 'Invalid credentials.'], 401);
            }

            $user = User::query()->where('status', 'active')->find($userId);
            if ($user === null) {
                DB::rollBack();

                return response()->json(['message' => 'Invalid credentials.'], 401);
            }
            $request->session()->forget('auth_membership_id');
            Auth::login($user);
            $request->session()->put('credential_version', (int) $user->credential_version);

            if (count($memberships) === 1) {
                $request->session()->put('auth_membership_id', $memberships[0]->id);
                DB::select('select set_config(?, ?, true)', ['app.tenant_id', $memberships[0]->tenant_id]);
                if ($memberships[0]->branch_id !== null) {
                    DB::select('select set_config(?, ?, true)', ['app.branch_id', $memberships[0]->branch_id]);
                }
            }

            DB::commit();

            return response()->json([
                'user' => new UserResource($user),
                'memberships' => array_map(static fn ($membership): array => [
                    'id' => $membership->id,
                ], $memberships),
                'membership_selected' => count($memberships) === 1,
            ]);
        } catch (\Throwable $exception) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            throw $exception;
        }
    }

    public function destroy(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['status' => 'ok']);
    }
}
