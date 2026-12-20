<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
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
            $allowed = $userId !== null
                ? DB::selectOne('select app.platform_admin_active(?::uuid) as ok', [$userId])
                : null;
            if ($userId === null || ! ($allowed->ok ?? false)) {
                DB::rollBack();

                return response()->json(['message' => 'Invalid credentials.'], 401);
            }

            DB::select('select set_config(?, ?, true)', ['app.user_id', $userId]);
            $user = User::query()->where('status', 'active')->find($userId);
            if ($user === null) {
                DB::rollBack();

                return response()->json(['message' => 'Invalid credentials.'], 401);
            }
            Auth::login($user);
            $request->session()->put('credential_version', (int) $user->credential_version);
            DB::commit();

            return response()->json([
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'status' => $user->status,
                ],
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
